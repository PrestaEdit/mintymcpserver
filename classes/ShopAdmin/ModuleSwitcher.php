<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PrestaShop\PrestaShop\Core\Module\ModuleOverrideChecker;

/**
 * Enables or disables an installed module shop by shop, as the Module Manager does.
 *
 * The back office goes through the Symfony ModuleManager, which is not available on the MCP front
 * controller: this class runs the same steps with the legacy API. The "before" hook the manager
 * fires, Module::enable() / disable() on each shop context (they fire actionModuleEnable /
 * actionModuleDisable and handle overrides), then what its Symfony subscribers do: switch the
 * module's back-office tabs and clear every cache.
 *
 * Module::enable() asks the container for the ModuleOverrideChecker, which the legacy front
 * container does not define (ServiceNotFoundException in every 9.x release). Without it, a module
 * that has no override is enabled with the exact steps of Module::enable() (9.0 to 9.3: its hook,
 * the module_shop row, module.active); a module with overrides is always refused, since only the
 * back office can check and install them (9.0 and 9.1 install them even when
 * PS_DISABLE_MODULE_OVERRIDES is on, so that setting cannot be relied on here).
 * The shop context of the request is restored afterwards, even when a step fails.
 *
 * Switching a module is not an ObjectModel write: while a tool call is recorded in the history,
 * the shops where it runs before and after are reported by hand (ChangeRecording), so the switch
 * can be undone.
 */
class ModuleSwitcher
{
    public function __construct(
        private readonly CacheClearer $cache,
        private readonly ModuleLogger $logger,
        private readonly ModuleRepository $modules,
    ) {
    }

    /**
     * Whether the employee profile may configure the module (Modules > Module Manager checks it
     * on top of the "edit" right of the page).
     */
    public function mayConfigure(int $idModule, \Employee $employee): bool
    {
        return (bool) \Module::getPermissionStatic($idModule, 'configure', $employee);
    }

    /**
     * Whether the employee profile may see the module in Modules > Module Manager (Team >
     * Permissions > Modules, "View"; PrestaShop 9.1+ hides the others there).
     */
    public function mayView(int $idModule, \Employee $employee): bool
    {
        return (bool) \Module::getPermissionStatic($idModule, 'view', $employee);
    }

    /**
     * Core classes the module overrides (its override folder), as Module::getOverrides() lists them.
     *
     * @return list<string>
     */
    public function overrides(string $name): array
    {
        $module = $this->load($name);

        return array_values(array_filter((array) $module->getOverrides(), 'is_string'));
    }

    /**
     * @param list<int> $shopIds shops where the state changes
     */
    public function switch(string $name, bool $active, array $shopIds): void
    {
        $module = $this->load($name);
        // Module::has() (PrestaShop 9) tells whether the core checks overrides on enable. Without it
        // (PrestaShop 8), a module with overrides is left to the back office.
        // @phpstan-ignore function.alreadyNarrowedType, class.notFound (has() is PrestaShop 9; the checker class is not in 8.1.0)
        $throughCore = !$active || (method_exists($module, 'has') && $module->has(ModuleOverrideChecker::class));
        if (!$throughCore && [] !== (array) $module->getOverrides()) {
            throw new ConflictException(
                sprintf('The module %s overrides core classes: its overrides can only be checked and installed from the back office.', $name),
                'Ask the user to enable it in Modules > Module Manager.'
            );
        }
        $recording = ChangeCapture::active();
        if (null !== $recording) {
            $this->reportSwitch($recording, $name, (int) $module->id, false);
        }
        \Hook::exec($active ? 'actionBeforeEnableModule' : 'actionBeforeDisableModule', ['moduleName' => $name]);

        $previousContext = \Shop::getContext();
        $previousId = match ($previousContext) {
            \Shop::CONTEXT_SHOP => \Shop::getContextShopID(),
            \Shop::CONTEXT_GROUP => \Shop::getContextShopGroupID(),
            default => null,
        };
        $done = [];
        try {
            foreach ($shopIds as $idShop) {
                \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
                $switched = match (true) {
                    !$active => $module->disable(),
                    $throughCore => $module->enable(),
                    default => $this->enableOnShop($module, $idShop),
                };
                if (!$switched) {
                    $errors = array_filter(array_map('strval', $module->getErrors()));
                    throw new ConflictException(
                        sprintf(
                            'PrestaShop refused to %s the module %s on shop %d%s%s',
                            $active ? 'enable' : 'disable',
                            $name,
                            $idShop,
                            [] === $errors ? '.' : ': ' . strip_tags(implode(' ', $errors)),
                            [] === $done ? '' : sprintf(' It was already changed on shops %s.', implode(', ', $done))
                        ),
                        'Read the module with module_get, then fix the cause in the back office (Modules > Module Manager).'
                    );
                }
                $done[] = $idShop;
            }
        } finally {
            \Shop::setContext($previousContext, $previousId);
            if ([] !== $done) {
                $this->afterSwitch($name, $active, $module);
            }
            if (null !== $recording) {
                $this->reportSwitch($recording, $name, (int) $module->id, true);
            }
        }
    }

    /**
     * Where the module runs before or after the switch, for the history. Never breaks the switch itself.
     */
    private function reportSwitch(ChangeRecording $recording, string $name, int $idModule, bool $switched): void
    {
        try {
            $enabledShops = $this->modules->shopsWhereEnabled($idModule);
            if ($switched) {
                $recording->moduleSwitched($name, $enabledShops);
            } else {
                $recording->moduleWillSwitch($name, $idModule, $enabledShops);
            }
        } catch (\Throwable $e) {
            // Never undone half way: the change set is listed but not undoable.
            $recording->markIncomplete();
            $this->logger->error(sprintf('History: the switch of module %s could not be recorded: %s', $name, $e->getMessage()), [
                'module' => $name,
            ]);
        }
    }

    private function load(string $name): \Module
    {
        $module = \Module::getInstanceByName($name);
        if (!$module instanceof \Module) {
            throw new ConflictException(
                sprintf('The files of module %s could not be loaded.', $name),
                'Check that its folder is still in /modules, from the back office (Modules > Module Manager).'
            );
        }

        return $module;
    }

    /**
     * The steps of Module::enable() for one shop, for a module without overrides.
     */
    private function enableOnShop(\Module $module, int $idShop): bool
    {
        \Hook::exec('actionModuleEnable', ['module' => $module]);
        $db = \Db::getInstance();
        $idModule = (int) $module->id;
        if ($idModule <= 0) {
            return false;
        }
        if (!$db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'module_shop` WHERE id_module = ' . $idModule . ' AND id_shop = ' . (int) $idShop, false)
            && !$db->insert('module_shop', ['id_module' => $idModule, 'id_shop' => (int) $idShop])
        ) {
            return false;
        }

        return $db->update('module', ['active' => 1], 'id_module = ' . $idModule);
    }

    private function afterSwitch(string $name, bool $active, \Module $module): void
    {
        // Tabs are shared by every shop: hide them only once no shop runs the module.
        if ($active || !$module->hasShopAssociations()) {
            $this->switchTabs($name, $active);
        }
        try {
            $this->cache->clearAll();
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Cache not cleared after module %s was switched: %s', $name, $e->getMessage()), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    private function switchTabs(string $name, bool $enabled): void
    {
        try {
            foreach (\Tab::getCollectionFromModule($name) as $tab) {
                if ($tab instanceof \Tab && (bool) $tab->enabled !== $enabled) {
                    $tab->enabled = $enabled;
                    $tab->save();
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('Back-office tabs of module %s not switched: %s', $name, $e->getMessage()));
        }
    }
}

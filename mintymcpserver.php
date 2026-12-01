<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\PersonalDataEraser;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Repository\TokenRepository;

class MintyMcpServer extends Module
{
    public const ADMIN_TAB = 'AdminMintyMcpServer';

    /**
     * Writes reported to the history while a tool call runs (History\ChangeRecording).
     * Outside a call, each of them returns at once.
     */
    public const HISTORY_HOOKS = [
        'actionObjectUpdateBefore',
        'actionObjectAddAfter',
        'actionObjectDeleteBefore',
        'actionObjectDeleteAfter',
        'actionConfigurationUpdateValueBefore',
        // GDPR erasure from the psgdpr module (the deletion of the customer that follows is caught too).
        'actionDeleteGDPRCustomer',
    ];

    public function __construct()
    {
        $this->name = 'mintymcpserver';
        $this->tab = 'administration';
        $this->version = '1.2.2';
        $this->author = 'Mintfull Agency';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.1.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = $this->trans('Minty MCP Server', [], 'Modules.Mintymcpserver.Admin');
        $this->description = $this->trans(
            'Connect Claude to your shop with your back-office account (OAuth) or personal keys, never beyond the permissions of the employee.',
            [],
            'Modules.Mintymcpserver.Admin'
        );
        $this->confirmUninstall = $this->trans(
            'All MCP tokens and the audit log will be deleted. Continue?',
            [],
            'Modules.Mintymcpserver.Admin'
        );

        $this->tabs = [
            [
                'route_name' => 'mintymcpserver_tokens',
                'class_name' => self::ADMIN_TAB,
                'visible' => true,
                'name' => [
                    'en' => 'MCP for Claude',
                    'fr' => 'MCP pour Claude',
                ],
                'parent_class_name' => 'AdminAdvancedParameters',
                'wording' => 'MCP for Claude',
                'wording_domain' => 'Modules.Mintymcpserver.Admin',
            ],
        ];
    }

    public function isUsingNewTranslationSystem(): bool
    {
        return true;
    }

    public function install(): bool
    {
        if (!parent::install()) {
            return false;
        }

        if (!$this->runSqlFile(__DIR__ . '/sql/install.php')
            || !(new ModuleSettings())->installDefaults()
            || !$this->registerHook('actionObjectEmployeeDeleteAfter')
            || !$this->registerHook('moduleRoutes')
            || !$this->registerHook(self::HISTORY_HOOKS)
            || !$this->createExtensionHook()
        ) {
            $this->uninstall();

            return false;
        }

        return true;
    }

    public function uninstall(): bool
    {
        // Photos dropped in the back office and not attached yet.
        \Mintfull\MintyMcpServer\Catalog\Images\DroppedImageStore::removeDirectory();
        $result = $this->runSqlFile(__DIR__ . '/sql/uninstall.php');
        $result = (new ModuleSettings())->uninstall() && $result;
        foreach (\Mintfull\MintyMcpServer\Translation\TranslationGuidelines::configurationKeys() as $key) {
            $result = \Configuration::deleteByName($key) && $result;
        }

        return parent::uninstall() && $result;
    }

    /**
     * The configure link of the module list opens the token page.
     */
    public function getContent(): void
    {
        Tools::redirectAdmin($this->context->link->getAdminLink(self::ADMIN_TAB));
    }

    /**
     * A deleted employee must not leave working tokens behind.
     *
     * @param array{object?: Employee} $params
     */
    public function hookActionObjectEmployeeDeleteAfter(array $params): void
    {
        $employee = $params['object'] ?? null;
        if ($employee instanceof Employee && $employee->id) {
            (new TokenRepository(Db::getInstance()))->revokeAllForEmployee((int) $employee->id);
            // Their changes stay listed for the super administrators, under no employee id.
            (new ChangeStore(Db::getInstance()))->forgetEmployee((int) $employee->id);
        }
    }

    /**
     * @param array{object?: ObjectModel} $params
     */
    public function hookActionObjectUpdateBefore(array $params): void
    {
        $object = $params['object'] ?? null;
        if ($object instanceof ObjectModel) {
            $this->reportWrite(static fn (ChangeRecording $recording) => $recording->objectWillChange($object));
        }
    }

    /**
     * @param array{object?: ObjectModel} $params
     */
    public function hookActionObjectAddAfter(array $params): void
    {
        $object = $params['object'] ?? null;
        if ($object instanceof ObjectModel) {
            $this->reportWrite(static fn (ChangeRecording $recording) => $recording->objectCreated($object));
        }
    }

    /**
     * @param array{object?: ObjectModel} $params
     */
    public function hookActionObjectDeleteBefore(array $params): void
    {
        $object = $params['object'] ?? null;
        if ($object instanceof ObjectModel) {
            $this->reportWrite(static fn (ChangeRecording $recording) => $recording->objectWillBeDeleted($object));
        }
    }

    /**
     * @param array{object?: ObjectModel} $params
     */
    public function hookActionObjectDeleteAfter(array $params): void
    {
        $object = $params['object'] ?? null;
        if ($object instanceof Customer && $object->id) {
            // GDPR: whatever deleted the customer, the history forgets them.
            $this->eraseSafely((int) $object->id);
        }
    }

    /**
     * Erasure requested from the official GDPR module (psgdpr), before it deletes the customer.
     * A request by e-mail or phone only (a guest) names no customer: nothing is kept of guests.
     *
     * @param array<string, mixed> $params the customer, as an array
     */
    public function hookActionDeleteGDPRCustomer(array $params): string
    {
        $idCustomer = (int) ($params['id'] ?? $params['id_customer'] ?? 0);
        if ($idCustomer > 0) {
            $this->eraseSafely($idCustomer);
        }

        return (string) json_encode(true);
    }

    /**
     * Fired by Configuration::updateValue() since PrestaShop 9.2.1. Before, the module's own
     * configuration writers report their keys themselves (ChangeRecording::configurationWillChange()).
     *
     * @param array{key?: string, values?: mixed, idShopGroup?: int|null, idShop?: int|null} $params
     */
    public function hookActionConfigurationUpdateValueBefore(array $params): void
    {
        $key = $params['key'] ?? null;
        if (!is_string($key)) {
            return;
        }
        $multilingual = is_array($params['values'] ?? null);
        $idShopGroup = isset($params['idShopGroup']) ? (int) $params['idShopGroup'] : null;
        $idShop = isset($params['idShop']) ? (int) $params['idShop'] : null;
        $this->reportWrite(static fn (ChangeRecording $recording) => $recording->configurationWillChange($key, $multilingual, $idShopGroup, $idShop));
    }

    /**
     * The GDPR clean-up of the history must never stop the deletion of a customer: errors are logged.
     *
     */
    private function eraseSafely(int $idCustomer): void
    {
        $logger = new ModuleLogger();
        try {
            (new PersonalDataEraser(new ChangeStore(Db::getInstance()), $logger))->customerDeleted($idCustomer);
        } catch (\Throwable $e) {
            $logger->error('History: the versions of a deleted customer could not be removed: ' . $e->getMessage());
        }
    }

    /**
     * Reports a write to the recording of the running tool call, if any. The history must never
     * break the write itself: an error is logged and the change set is marked incomplete, so it
     * is never undone partially.
     *
     * @param \Closure(ChangeRecording): void $report
     */
    private function reportWrite(\Closure $report): void
    {
        $recording = ChangeCapture::active();
        if (null === $recording) {
            return;
        }
        try {
            $report($recording);
        } catch (\Throwable $e) {
            $recording->markIncomplete();
            (new ModuleLogger())->error('History: a write of the tool call could not be recorded: ' . $e->getMessage(), [
                'tool' => $recording->tool,
                'id_shop' => $recording->idShop,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    /**
     * OAuth discovery documents. MCP clients look for them under the issuer
     * ({shop}/module/mintymcpserver/.well-known/...) and under the domain root (/.well-known/...).
     * The bare /.well-known/oauth-protected-resource is left alone: it describes the MCP server at
     * the domain root (ps_mcp_server on PrestaShop 9.2+), ours is announced in WWW-Authenticate.
     *
     * @return array<string, array<string, mixed>>
     */
    public function hookModuleRoutes(): array
    {
        $routes = [];
        $documents = [
            'resource' => [
                'module/mintymcpserver/.well-known/oauth-protected-resource',
                '.well-known/oauth-protected-resource/module/mintymcpserver/mcp',
            ],
            'server' => [
                'module/mintymcpserver/.well-known/oauth-authorization-server',
                'module/mintymcpserver/.well-known/openid-configuration',
                '.well-known/oauth-authorization-server/module/mintymcpserver',
                '.well-known/openid-configuration/module/mintymcpserver',
                '.well-known/oauth-authorization-server',
            ],
        ];
        foreach ($documents as $document => $rules) {
            foreach ($rules as $index => $rule) {
                $routes['module-mintymcpserver-wellknown-' . $document . '-' . $index] = [
                    'controller' => 'wellknown',
                    'rule' => $rule,
                    'keywords' => [],
                    'params' => ['fc' => 'module', 'module' => $this->name, 'document' => $document],
                ];
            }
        }

        return $routes;
    }

    private function runSqlFile(string $file): bool
    {
        $queries = require $file;
        foreach ($queries as $query) {
            if (!Db::getInstance()->execute($query)) {
                (new ModuleLogger())->error('Installation SQL failed: ' . Db::getInstance()->getMsgError());

                return false;
            }
        }

        return true;
    }

    /**
     * Declares the hooks custom modules use to add their own rights, tools and prompts (docs/EXTENDING.md).
     * Also called by the upgrade scripts: a hook already declared is left as it is.
     */
    public function createExtensionHook(): bool
    {
        $hooks = [
            McpServerFactory::HOOK_REGISTER_RIGHTS => [
                'Minty MCP Server: register rights',
                'Receives a right registrar ($params["rights"]) so that modules can declare their own MCP rights.',
            ],
            McpServerFactory::HOOK_REGISTER_TOOLS => [
                'Minty MCP Server: register tools',
                'Receives the MCP tool registry ($params["registry"]) so that modules can add tool providers.',
            ],
        ];

        $result = true;
        foreach ($hooks as $name => [$title, $description]) {
            if (Hook::getIdByName($name)) {
                continue;
            }
            $hook = new Hook();
            $hook->name = $name;
            $hook->title = $title;
            $hook->description = $description;
            $result = (bool) $hook->add() && $result;
        }

        return $result;
    }
}

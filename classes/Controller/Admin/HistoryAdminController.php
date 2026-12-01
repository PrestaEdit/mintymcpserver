<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

use Mintfull\MintyMcpServer\Admin\AdminDate;
use Mintfull\MintyMcpServer\Admin\AssetVersions;
use Mintfull\MintyMcpServer\Controller\Admin\Compat\LegacyAdminSecurity;
use Mintfull\MintyMcpServer\Controller\Admin\Compat\LegacyDemoRestricted;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeSetPresenter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\HistoryAccess;
use Mintfull\MintyMcpServer\History\PrestaShopObjects;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PrestaShopBundle\Security\Attribute\AdminSecurity;
use PrestaShopBundle\Security\Attribute\DemoRestricted;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "History" tab: the changes made through Claude, what each one changed, and the undo button.
 *
 * Seeing the page follows the "MCP for Claude" tab permissions; an employee sees their own changes,
 * a super administrator those of everyone. Undoing needs the update permission of the tab, and
 * every right of the tool that made the change, as in the employee's PrestaShop profile.
 */
final class HistoryAdminController extends AbstractAdminController
{
    private const DOMAIN = 'Modules.Mintymcpserver.Admin';
    private const CSRF_ID = 'mintymcpserver_history';
    // Each set decodes its payloads: pages stay short.
    private const PER_PAGE = 10;

    private ?\Employee $employee = null;
    private ?HistoryAccess $access = null;

    public function __construct(
        private readonly ChangeStore $store,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function indexAction(Request $request): Response
    {
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->render('@Modules/mintymcpserver/views/templates/admin/select_shop.html.twig', $this->layout([]));
        }
        $employee = $this->currentEmployee();
        $page = max(1, $request->query->getInt('page', 1));
        $result = $this->store->page($idShop, $employee->isSuperAdmin() ? null : (int) $employee->id, null, $page, self::PER_PAGE);

        $rows = [];
        foreach ($result['sets'] as $set) {
            $rows[] = $this->presentSet($set);
        }

        return $this->render('@Modules/mintymcpserver/views/templates/admin/history.html.twig', $this->layout([
            'layoutTitle' => $this->trans('History of the changes', [], self::DOMAIN),
            'rows' => $rows,
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'isSuperAdmin' => $employee->isSuperAdmin(),
            'keepPerObject' => ChangeStore::KEEP_PER_OBJECT,
            'keepDays' => ChangeStore::KEEP_DAYS,
        ]));
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function showAction(int $changeId): Response
    {
        $set = $this->findVisible($changeId);
        if (null === $set) {
            $this->addFlash('error', $this->trans('This change is not in the history, or is not yours.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_history');
        }
        $access = $this->access();
        $denial = $access->denial($set, $this->currentEmployee(), $this->rightsOfEmployee(), true);
        // Values only for who may undo it: the same rights as the tool that wrote them.
        $preview = ChangeSetPresenter::preview($this->reverter()->preview($set, (int) $this->currentEmployee()->id, $this->currentEmployee()->isSuperAdmin()), null === $denial && $access->showsValues($set), $this->showsPersonalData());

        return $this->render('@Modules/mintymcpserver/views/templates/admin/history_change.html.twig', $this->layout([
            'layoutTitle' => $this->trans('Change %id%', ['%id%' => $set->id], self::DOMAIN),
            'row' => $this->presentSet($set),
            'objects' => array_map(fn (array $object): array => $this->presentStep($object), $preview['objects']),
            'canRevert' => $preview['can_revert'] && null === $denial,
            'blocker' => null === $preview['blocker'] ? null : (
                'changed_since' === $preview['blocker'] && [] === $preview['later_change_ids']
                    ? $this->trans('Values were changed outside Claude since (back office): fix them by hand if needed', [], self::DOMAIN)
                    : $this->blockerText($preview['blocker'], $set)
            ),
            'denial' => null === $denial ? null : $this->denialLabel($denial),
            'laterChangeIds' => $preview['later_change_ids'],
            'csrfId' => self::CSRF_ID,
        ]));
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('update', request.get('_legacy_controller'))", redirectRoute="mintymcpserver_history")
     * @LegacyDemoRestricted(redirectRoute="mintymcpserver_history")
     */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", redirectRoute: 'mintymcpserver_history')]
    #[DemoRestricted(redirectRoute: 'mintymcpserver_history')]
    public function revertAction(Request $request, int $changeId): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->trans('Invalid security token, please try again.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_history_show', ['changeId' => $changeId]);
        }
        $set = $this->findVisible($changeId);
        if (null === $set) {
            $this->addFlash('error', $this->trans('This change is not in the history, or is not yours.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_history');
        }
        $employee = $this->currentEmployee();
        $denial = $this->access()->denial($set, $employee, $this->rightsOfEmployee(), true);
        if (null !== $denial) {
            $this->addFlash('error', $this->denialLabel($denial));

            return $this->redirectToRoute('mintymcpserver_history_show', ['changeId' => $changeId]);
        }

        try {
            $result = $this->reverter()->revert($set, (int) $employee->id, null, (int) $employee->id_lang, $employee->isSuperAdmin());
        } catch (RevertFailed $e) {
            if (null === $e->partialChangeId) {
                $this->addFlash('error', $this->blockerText((string) ($e->preview['blocker'] ?? 'changed_since'), $set));
            } else {
                $this->addFlash('error', $this->trans(
                    'The undo stopped half way. What was already put back is change %id%: undo it to cancel. The rest cannot be undone automatically any more: fix it by hand. Check the objects concerned.',
                    ['%id%' => $e->partialChangeId],
                    self::DOMAIN
                ));
            }

            return $this->redirectToRoute('mintymcpserver_history_show', ['changeId' => $changeId]);
        } catch (\Throwable $e) {
            $this->logger->error('History: revert from the back office failed: ' . $e->getMessage(), ['id_change_set' => $changeId], (int) $employee->id);
            $this->addFlash('error', $this->trans('The change could not be undone. Details are in Advanced Parameters > Logs.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_history_show', ['changeId' => $changeId]);
        }

        $this->addFlash('success', null === $result['revert_change_id']
            ? $this->trans('Change %id% is undone.', ['%id%' => $set->id], self::DOMAIN)
            : $this->trans('Change %id% is undone. The undo is change %undo%: undo it to put the values back.', ['%id%' => $set->id, '%undo%' => $result['revert_change_id']], self::DOMAIN));

        return $this->redirectToRoute('mintymcpserver_history');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSet(ChangeSet $set): array
    {
        $objects = [];
        foreach ($set->records as $record) {
            $objects[] = [
                'type' => $this->typeLabel($record->objectType),
                'id' => $record->objectId,
                'label' => ChangeSetPresenter::label($record->objectType, $record->label, $this->showsPersonalData()),
                'operation' => $this->operationLabel($record->operation->value),
                'fields' => match ($record->operation) {
                    ChangeOperation::CONFIGURATION => [],
                    // Stock (phase 2): the movement, signed.
                    ChangeOperation::STOCK => [sprintf('quantity %+d', (int) ($record->payload['delta'] ?? 0))],
                    default => $record->changedFields(),
                },
            ];
            // ---- Product links ----
            if (ChangeOperation::PRODUCT_LINKS === $record->operation) {
                $objects[array_key_last($objects)]['fields'] = array_map(fn (string $kind): string => $this->linkKindLabel($kind), $record->changedFields());
            }
            // ---- end of product links ----
        }
        $blocker = $set->blocker();

        return [
            'id' => $set->id,
            'date' => AdminDate::fromDatabase($set->date) ?? $set->date,
            'employee' => $set->employeeName,
            'connection' => '' === $set->tokenName ? $this->trans('Back office', [], self::DOMAIN) : $set->tokenName,
            'tool' => $set->tool,
            'failed' => ChangeSet::STATUS_FAILED === $set->status,
            'objects' => $objects,
            'missing' => max(0, $set->objectCount - count($set->records)),
            'undoable' => $set->isUndoable(),
            'blocker' => null === $blocker ? null : $this->blockerText($blocker, $set),
            'revertsId' => $set->revertsId,
            'revertedById' => $set->revertedById,
        ];
    }

    /**
     * @param array<string, mixed> $object
     *
     * @return array<string, mixed>
     */
    private function presentStep(array $object): array
    {
        $languages = [];
        foreach (\Language::getLanguages(false) as $language) {
            $languages[(int) $language['id_lang']] = strtoupper((string) $language['iso_code']);
        }
        $fields = [];
        foreach (is_array($object['fields'] ?? null) ? $object['fields'] : [] as $field) {
            $idLang = $field['id_lang'] ?? null;
            // Modules (phase 2): one line per shop.
            $shop = isset($field['id_shop']) ? ' (' . $this->trans('shop %id%', ['%id%' => (int) $field['id_shop']], self::DOMAIN) . ')' : '';
            $fields[] = [
                'name' => (string) $field['field'] . (null === $idLang ? '' : ' (' . ($languages[(int) $idLang] ?? (int) $idLang) . ')') . $shop,
                'now' => self::display($field['now'] ?? null),
                'restored' => self::display($field['restored'] ?? null),
            ];
            // ---- Product links ----
            if (ChangeOperation::PRODUCT_LINKS->value === ($object['operation'] ?? null)) {
                $fields[array_key_last($fields)] = [
                    'name' => $this->linkKindLabel((string) $field['field'])
                        . (isset($field['id_feature']) ? ' #' . (int) $field['id_feature'] : '')
                        . (null === $idLang ? '' : ' (' . ($languages[(int) $idLang] ?? (int) $idLang) . ')'),
                    'now' => self::displayLinks($field['now'] ?? null),
                    'restored' => self::displayLinks($field['restored'] ?? null),
                ];
            }
            // ---- end of product links ----
        }
        $conflicts = [];
        foreach (is_array($object['conflicts'] ?? null) ? $object['conflicts'] : [] as $conflict) {
            $shop = isset($conflict['id_shop']) ? ' (' . $this->trans('shop %id%', ['%id%' => (int) $conflict['id_shop']], self::DOMAIN) . ')' : '';
            $conflicts[] = $this->linkConflictLabel($conflict) ?? $this->conflictLabel((string) ($conflict['reason'] ?? ''), (string) ($conflict['field'] ?? '') . $shop);
        }

        // Deletions (phase 2): why it cannot be recreated, what its recreation does not give back.
        $notes = [];
        if (is_string($object['deletion_reason'] ?? null)) {
            $notes[] = $this->deletionReasonLabel($object['deletion_reason']);
        }
        foreach (is_array($object['not_restored'] ?? null) ? $object['not_restored'] : [] as $what) {
            $notes[] = $this->notRestoredLabel((string) $what);
        }

        return [
            'type' => $this->typeLabel((string) $object['type']),
            'id' => (int) $object['id'],
            'label' => (string) $object['label'],
            'action' => $this->actionLabel((string) $object['action']),
            'fields' => $fields,
            'conflicts' => $conflicts,
            'notes' => array_values(array_filter($notes, static fn (string $note): bool => '' !== $note)),
        ];
    }

    private static function display(mixed $value): string
    {
        if (null === $value) {
            return '∅';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = $key . ': ' . (null === $item ? '∅' : (is_scalar($item) ? (string) $item : ''));
            }

            return implode(' | ', $parts);
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private function typeLabel(string $type): string
    {
        $labels = [
            'Product' => $this->trans('Product', [], self::DOMAIN),
            'Combination' => $this->trans('Combination', [], self::DOMAIN),
            'Category' => $this->trans('Category', [], self::DOMAIN),
            'CMS' => $this->trans('CMS page', [], self::DOMAIN),
            'CMSCategory' => $this->trans('CMS category', [], self::DOMAIN),
            'Manufacturer' => $this->trans('Brand', [], self::DOMAIN),
            'Supplier' => $this->trans('Supplier', [], self::DOMAIN),
            'Feature' => $this->trans('Feature', [], self::DOMAIN),
            'FeatureValue' => $this->trans('Feature value', [], self::DOMAIN),
            'AttributeGroup' => $this->trans('Attribute', [], self::DOMAIN),
            'ProductAttribute' => $this->trans('Attribute value', [], self::DOMAIN),
            'CartRule' => $this->trans('Cart rule', [], self::DOMAIN),
            'SpecificPriceRule' => $this->trans('Catalog price rule', [], self::DOMAIN),
            'SpecificPrice' => $this->trans('Specific price', [], self::DOMAIN),
            'Customer' => $this->trans('Customer', [], self::DOMAIN),
            'Address' => $this->trans('Address', [], self::DOMAIN),
            'Meta' => $this->trans('SEO page', [], self::DOMAIN),
            'Image' => $this->trans('Photo', [], self::DOMAIN),
            'Configuration' => $this->trans('Setting', [], self::DOMAIN),
            // Stock and modules (phase 2)
            'StockAvailable' => $this->trans('Stock', [], self::DOMAIN),
            'Module' => $this->trans('Module', [], self::DOMAIN),
        ];

        return $labels[$type] ?? $type;
    }

    private function operationLabel(string $operation): string
    {
        return match ($operation) {
            ChangeOperation::CREATE->value => $this->trans('created', [], self::DOMAIN),
            ChangeOperation::DELETE->value => $this->trans('deleted', [], self::DOMAIN),
            ChangeOperation::CONFIGURATION->value => $this->trans('setting changed', [], self::DOMAIN),
            // ---- Product links ----
            ChangeOperation::PRODUCT_LINKS->value => $this->trans('links changed', [], self::DOMAIN),
            // ---- end of product links ----
            // Stock (phase 2)
            ChangeOperation::STOCK->value => $this->trans('stock movement', [], self::DOMAIN),
            // Modules (phase 2)
            ChangeOperation::MODULE->value => $this->trans('module enabled or disabled', [], self::DOMAIN),
            // Phase 2: a light object, recreated by the undo.
            ChangeOperation::DELETE_UNDOABLE->value => $this->trans('deleted, can be recreated', [], self::DOMAIN),
            default => $this->trans('changed', [], self::DOMAIN),
        };
    }

    private function actionLabel(string $action): string
    {
        return match ($action) {
            'restore_fields' => $this->trans('The old values are put back', [], self::DOMAIN),
            'delete' => $this->trans('Created by this change: it is deleted', [], self::DOMAIN),
            'already_removed' => $this->trans('Already deleted since: nothing to do', [], self::DOMAIN),
            'restore_value' => $this->trans('The old value is put back', [], self::DOMAIN),
            'remove_value' => $this->trans('The value did not exist: it is removed', [], self::DOMAIN),
            'cannot_restore_deletion' => $this->trans('Deleted by this change: cannot be restored', [], self::DOMAIN),
            // ---- Product links ----
            'restore_links' => $this->trans('The old links are put back', [], self::DOMAIN),
            // ---- end of product links ----
            // Stock (phase 2)
            'stock_movement' => $this->trans('The opposite stock movement is saved in your name, whatever was sold since', [], self::DOMAIN),
            // Modules (phase 2)
            'switch_module' => $this->trans('The module goes back to its previous state on these shops', [], self::DOMAIN),
            'recreate' => $this->trans('Deleted by this change: it is recreated with the same id', [], self::DOMAIN),
            default => '',
        };
    }

    private function blockerLabel(string $blocker): string
    {
        return match ($blocker) {
            ChangeSet::NOTE_REVERTED => $this->trans('Already undone', [], self::DOMAIN),
            ChangeSet::NOTE_TRUNCATED => $this->trans('Too many objects to be undone automatically', [], self::DOMAIN),
            ChangeSet::NOTE_TOO_LARGE => $this->trans('A value, or the whole change, is too large to be kept', [], self::DOMAIN),
            ChangeSet::NOTE_DELETION => $this->trans('Contains a deletion, which cannot be undone', [], self::DOMAIN),
            ChangeSet::NOTE_EXPIRED => $this->trans('Too old: newer versions replaced it in the history', [], self::DOMAIN),
            ChangeReverter::BLOCKER_SHOPS => $this->trans('Touches shops you cannot manage, or left this shop', [], self::DOMAIN),
            ChangeReverter::BLOCKER_OTHER_SHOP => $this->trans('Written for another shop: undo it from that shop', [], self::DOMAIN),
            ChangeReverter::BLOCKER_ACCOUNT => $this->trans('Created a customer account: never removed by an undo', [], self::DOMAIN),
            ChangeSet::NOTE_IN_PROGRESS => $this->trans('Being undone, or an undo of it stopped', [], self::DOMAIN),
            ChangeSet::NOTE_INCOMPLETE => $this->trans('Part of it could not be recorded', [], self::DOMAIN),
            ChangeSet::NOTE_MULTISHOP => $this->trans('Wrote several shops at once: undo it shop by shop by hand', [], self::DOMAIN),
            ChangeSet::NOTE_ERASED => $this->trans('Concerned a customer deleted since: removed from the history (GDPR)', [], self::DOMAIN),
            // Stock (phase 2)
            ChangeReverter::BLOCKER_STOCK_PACK => $this->trans('A pack that takes its quantity from its products has no stock of its own to move back', [], self::DOMAIN),
            ChangeReverter::BLOCKER_STOCK_SHOPS => $this->trans('This stock is shared with shops your account cannot manage', [], self::DOMAIN),
            // Modules (phase 2)
            ChangeReverter::BLOCKER_USE_MODULE_TOOL => $this->trans('Switching this module back needs an explicit confirmation: do it in Modules > Module Manager', [], self::DOMAIN),
            ChangeReverter::BLOCKER_MODULE_NOT_ALLOWED => $this->trans('Your profile may not configure this module on every shop concerned', [], self::DOMAIN),
            default => $this->trans('Values changed again since: undo the later changes first', [], self::DOMAIN),
        };
    }

    private function conflictLabel(string $reason, string $field): string
    {
        return match ($reason) {
            'deleted_since' => $this->trans('Deleted since this change', [], self::DOMAIN),
            'edited_since_creation' => $this->trans('Edited since it was created', [], self::DOMAIN),
            'not_on_this_shop' => $this->trans('No longer on this shop', [], self::DOMAIN),
            'value_taken_since' => $this->trans('%field% is used by another object since: it would be there twice', ['%field%' => $field], self::DOMAIN),
            'changed_by_later_change' => $this->trans('Changed by a later change: undo it first', [], self::DOMAIN),
            'used_by_products_since' => $this->trans('Given to other products since: removing it would take it off them', [], self::DOMAIN),
            // Stock (phase 2)
            ChangeReverter::BLOCKER_STOCK_PACK => $this->trans('This pack takes its quantity from its products', [], self::DOMAIN),
            ChangeReverter::BLOCKER_STOCK_SHOPS => $this->trans('Shared with shops your account cannot manage', [], self::DOMAIN),
            // Modules (phase 2)
            ChangeReverter::MODULE_SELF => $this->trans('This undo would disable this MCP module itself', [], self::DOMAIN),
            ChangeReverter::MODULE_IMPACT => $this->trans('Disabling it affects the storefront (payment, carrier or critical module)', [], self::DOMAIN),
            ChangeReverter::MODULE_OVERRIDES => $this->trans('It overrides core classes: only the Module Manager can switch it here', [], self::DOMAIN),
            ChangeReverter::BLOCKER_MODULE_NOT_ALLOWED => $this->trans('Your profile may not configure it on these shops', [], self::DOMAIN),
            // Phase 2: creations on several shops, recreations of deleted objects.
            'added_to_other_shops_since' => $this->trans('Added to other shops since it was created', [], self::DOMAIN),
            DeletionPolicy::CONFLICT_EXISTS_AGAIN => $this->trans('An object with this id exists again', [], self::DOMAIN),
            DeletionPolicy::CONFLICT_OWNER_DELETED => $this->trans('What it belonged to was deleted since', [], self::DOMAIN),
            DeletionPolicy::CONFLICT_LINKED_ROWS_EXIST => $this->trans('The ids of its conditions are taken again', [], self::DOMAIN),
            DeletionPolicy::CONFLICT_LINK_BLOCK_CHANGED => $this->trans('A footer link block that listed it was changed since', [], self::DOMAIN),
            default => $this->trans('%field% changed again since', ['%field%' => $field], self::DOMAIN),
        };
    }

    // ---- Product links ----

    private function linkKindLabel(string $kind): string
    {
        return match ($kind) {
            ProductLinks::CATEGORIES => $this->trans('Categories', [], self::DOMAIN),
            ProductLinks::TAGS => $this->trans('Tags', [], self::DOMAIN),
            ProductLinks::ACCESSORIES => $this->trans('Related products', [], self::DOMAIN),
            ProductLinks::FEATURES => $this->trans('Features', [], self::DOMAIN),
            default => $kind,
        };
    }

    /**
     * @param mixed $conflict
     */
    private function linkConflictLabel(mixed $conflict): ?string
    {
        if (!is_array($conflict)) {
            return null;
        }
        $kind = $this->linkKindLabel((string) ($conflict['field'] ?? ''));

        return match ($conflict['reason'] ?? null) {
            'links_changed_since' => $this->trans('%field% changed again since', ['%field%' => $kind], self::DOMAIN),
            'link_target_deleted' => $this->trans('%field%: items deleted since this change: %ids%', [
                '%field%' => $kind,
                '%ids%' => implode(', ', array_map('intval', is_array($conflict['ids'] ?? null) ? $conflict['ids'] : [])),
            ], self::DOMAIN),
            'links_not_kept' => $this->trans('These links were not kept in the history', [], self::DOMAIN),
            default => null,
        };
    }

    /**
     * A list of ids or names, one after the other.
     */
    private static function displayLinks(mixed $value): string
    {
        if (!is_array($value)) {
            return self::display($value);
        }
        $items = array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value);

        return [] === $items ? '∅' : implode(', ', $items);
    }

    // ---- end of product links ----

    // --- Deletions (phase 2) ---

    /**
     * The blocker, naming the deletions that cannot be undone.
     */
    private function blockerText(string $blocker, ChangeSet $set): string
    {
        if (ChangeSet::NOTE_DELETION !== $blocker || [] === $set->unrestorableDeletions()) {
            return $this->blockerLabel($blocker);
        }
        $names = [];
        foreach ($set->unrestorableDeletions() as $record) {
            $names[] = trim($this->typeLabel($record->objectType) . ' #' . $record->objectId . ' ' . ChangeSetPresenter::label($record->objectType, $record->label, $this->showsPersonalData()))
                . ' (' . $this->deletionReasonLabel(ChangeSet::deletionReason($record)) . ')';
        }

        return $this->trans('Contains a deletion that cannot be undone: %objects%', ['%objects%' => implode('; ', $names)], self::DOMAIN);
    }

    private function deletionReasonLabel(string $reason): string
    {
        return match ($reason) {
            DeletionPolicy::REASON_CART_RULE_CONDITIONS => $this->trans('Cart rule conditions on it were removed with it', [], self::DOMAIN),
            DeletionPolicy::REASON_NOT_EMPTY => $this->trans('It was deleted with its pages and sub-categories', [], self::DOMAIN),
            DeletionPolicy::REASON_PARTIAL => $this->trans('Taken off some shops only: the other shops keep it', [], self::DOMAIN),
            DeletionPolicy::REASON_SNAPSHOT_FAILED => $this->trans('Its state could not be read before the deletion', [], self::DOMAIN),
            DeletionPolicy::REASON_TOO_MANY_LINKS => $this->trans('Too many carts or rows were linked to it to keep them', [], self::DOMAIN),
            DeletionPolicy::REASON_ERASED => $this->trans('The customer was deleted: nothing of them is kept (GDPR)', [], self::DOMAIN),
            default => $this->trans('Deleting this kind of object also removes data the history does not keep', [], self::DOMAIN),
        };
    }

    private function notRestoredLabel(string $what): string
    {
        return match ($what) {
            DeletionPolicy::NOT_RESTORED_LOGO => $this->trans('The logo is not put back: add it again from the back office', [], self::DOMAIN),
            DeletionPolicy::NOT_RESTORED_OPEN_CARTS => $this->trans('Carts not yet ordered that used this address do not get it back', [], self::DOMAIN),
            'packs_lowered' => $this->trans('Packs lowered with this product are not raised back: adjust their stock by hand', [], self::DOMAIN),
            default => '',
        };
    }

    /**
     * @param array{reason: string, right: string|null} $denial
     */
    private function denialLabel(array $denial): string
    {
        return match ($denial['reason']) {
            HistoryAccess::DENIED_NOT_YOURS => $this->trans('Only its author or a super administrator can undo this change.', [], self::DOMAIN),
            HistoryAccess::DENIED_UNCOVERED_OBJECT => $this->trans('Undoing this change would create or delete an object no right covers: only a super administrator can undo it.', [], self::DOMAIN),
            HistoryAccess::DENIED_UNKNOWN_TOOL => $this->trans('The tool that made this change is no longer installed: only a super administrator can undo it.', [], self::DOMAIN),
            default => $this->trans('Undoing this change needs the same rights as the tool that made it (%right%).', ['%right%' => (string) $denial['right']], self::DOMAIN),
        };
    }

    private function findVisible(int $changeId): ?ChangeSet
    {
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return null;
        }
        $set = $this->store->find($idShop, $changeId);
        $employee = $this->currentEmployee();
        if (null === $set || (!$employee->isSuperAdmin() && $set->idEmployee !== (int) $employee->id)) {
            return null;
        }

        return $set;
    }

    /**
     * @return \Closure(RightInterface): bool
     */
    private function rightsOfEmployee(): \Closure
    {
        $employee = $this->currentEmployee();
        if ($employee->isSuperAdmin()) {
            return static fn (RightInterface $right): bool => true;
        }
        $checker = $this->permissionChecker;

        return static fn (RightInterface $right): bool => $checker->isGranted($employee, $right);
    }

    /**
     * Names of customers only for employees allowed to see personal data, as through MCP.
     */
    private function showsPersonalData(): bool
    {
        $employee = $this->currentEmployee();

        return $employee->isSuperAdmin() || $this->permissionChecker->isGranted($employee, Capability::PERSONAL_DATA_READ);
    }

    private function access(): HistoryAccess
    {
        // The tools of other modules count too: built once, only on the pages that check rights.
        return $this->access ??= new HistoryAccess($this->store, McpServerFactory::buildRegistry(\Db::getInstance()));
    }

    private function reverter(): ChangeReverter
    {
        return new ChangeReverter($this->store, new PrestaShopObjects(), $this->logger);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function layout(array $parameters): array
    {
        return $parameters + [
            'layoutTitle' => $this->trans('History of the changes', [], self::DOMAIN),
            'activeTab' => 'history',
            'showSettingsTab' => $this->currentEmployee()->isSuperAdmin(),
            'enableSidebar' => true,
            'assetVersions' => AssetVersions::forModule(AssetVersions::moduleDir()),
        ];
    }

    private function currentShopId(): ?int
    {
        $shopContext = $this->adminShopContext();
        if ($shopContext->isSingleShopContext()) {
            $idShop = $shopContext->getId();
        } elseif (!\Shop::isFeatureActive()) {
            $idShop = (int) \Configuration::get('PS_SHOP_DEFAULT');
        } else {
            return null;
        }

        return $this->permissionChecker->canAccessShop($this->currentEmployee(), $idShop) ? $idShop : null;
    }

    private function currentEmployee(): \Employee
    {
        if (null !== $this->employee) {
            return $this->employee;
        }

        $employee = new \Employee($this->contextEmployeeId());
        if (!\Validate::isLoadedObject($employee)) {
            throw $this->createAccessDeniedException();
        }

        return $this->employee = $employee;
    }
}

<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

use Mintfull\MintyMcpServer\Admin\AdminDate;
use Mintfull\MintyMcpServer\Admin\AssetVersions;
use Mintfull\MintyMcpServer\Admin\LogRowPresenter;
use Mintfull\MintyMcpServer\Admin\ReturnRoute;
use Mintfull\MintyMcpServer\Admin\RightsSummary;
use Mintfull\MintyMcpServer\Admin\SensitiveRight;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Controller\Admin\Compat\LegacyAdminSecurity;
use Mintfull\MintyMcpServer\Controller\Admin\Compat\LegacyDemoRestricted;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\IssuedToken;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\TokenIssueException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\OAuth\LoginCodeMailer;
use Mintfull\MintyMcpServer\OAuth\LoginCodeTestMailer;
use Mintfull\MintyMcpServer\OAuth\LoginPageState;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;
use Mintfull\MintyMcpServer\OAuth\TestMailResult;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\IpMatcher;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;
use Mintfull\MintyMcpServer\Service\TokenIssuer;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;
use PrestaShopBundle\Security\Attribute\AdminSecurity;
use PrestaShopBundle\Security\Attribute\DemoRestricted;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back-office pages: personal tokens, audit log and (super admin only) module settings.
 *
 * Access to the page itself follows the "MCP for Claude" tab permissions. On top of that,
 * an employee only sees and manages their own tokens; super admins see every token.
 */
class McpAdminController extends AbstractAdminController
{
    private const DOMAIN = 'Modules.Mintymcpserver.Admin';
    private const CSRF_ID = 'mintymcpserver';
    private const ADMIN_TAB = 'AdminMintyMcpServer';
    private const LOGS_PER_PAGE = 50;
    private const LIFETIME_CHOICES = [7, 30, 90, 180, 365];

    private ?\Employee $employee = null;

    private ?RightsSummary $rightsSummary = null;

    public function __construct(
        private readonly ModuleSettings $settings,
        private readonly TokenRepository $tokens,
        private readonly AuditLogRepository $auditLog,
        private readonly AccessResolver $accessResolver,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly TokenIssuer $tokenIssuer,
        private readonly TranslationGuidelines $guidelines,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function tokensAction(Request $request): Response
    {
        $employee = $this->currentEmployee();
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->renderShopSelectionRequired();
        }

        $tokens = $this->tokens->findByEmployeeAndShop($employee->isSuperAdmin() ? null : (int) $employee->id, $idShop);
        $now = new \DateTimeImmutable();
        $hasOwnActiveToken = [] !== array_filter(
            $tokens,
            static fn (Token $token): bool => $token->idEmployee === (int) $employee->id && $token->isUsable($now)
        );
        // Usable connections first; revoked and expired ones are folded away below them.
        $active = array_values(array_filter($tokens, static fn (Token $token): bool => $token->isUsable($now)));
        $inactive = array_values(array_filter($tokens, static fn (Token $token): bool => !$token->isUsable($now)));
        $oauthEnabled = $this->settings->isOAuthEnabled($idShop) && OAuthUrls::forShop($idShop)->friendlyUrls();

        return $this->render('@Modules/mintymcpserver/views/templates/admin/tokens.html.twig', $this->layout('tokens', [
            'layoutTitle' => $this->trans('MCP for Claude', [], self::DOMAIN),
            'layoutHeaderToolbarBtn' => [
                'add' => [
                    'href' => $this->generateUrl('mintymcpserver_token_create'),
                    'desc' => $this->trans('Create an access key', [], self::DOMAIN),
                    'icon' => 'add_circle_outline',
                ],
            ],
            'tokens' => array_map(fn (Token $token): array => $this->presentToken($token, $now, $employee), $active),
            'inactiveTokens' => array_map(fn (Token $token): array => $this->presentToken($token, $now, $employee), $inactive),
            'isSuperAdmin' => $employee->isSuperAdmin(),
            'moduleEnabled' => $this->settings->isEnabled($idShop),
            'endpointUrl' => $this->endpointUrl($idShop),
            'oauthEnabled' => $oauthEnabled,
            'loginPage' => $oauthEnabled ? $this->presentLoginPage($idShop) : null,
            // Same rule as the settings page, which performs the action.
            'canManageLoginPage' => $employee->isSuperAdmin(),
            'loginPageMinutes' => LoginPageState::DEFAULT_DURATION,
            'claudeCodeOAuthCommand' => sprintf('claude mcp add --transport http --scope user %s %s', $this->serverName($idShop), $this->endpointUrl($idShop)),
            'resourceMetadataUrl' => OAuthUrls::forShop($idShop)->resourceMetadata(),
            'serverMetadataUrl' => OAuthUrls::forShop($idShop)->authorizationServerMetadata(),
            'csrfId' => self::CSRF_ID,
            'showOnboarding' => !$hasOwnActiveToken,
            'diagnostics' => $this->diagnostics($idShop, $employee),
        ]));
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('create', request.get('_legacy_controller'))", redirectRoute="mintymcpserver_tokens")
     */
    #[AdminSecurity("is_granted('create', request.get('_legacy_controller'))", redirectRoute: 'mintymcpserver_tokens')]
    public function createTokenAction(Request $request): Response
    {
        $employee = $this->currentEmployee();
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->renderShopSelectionRequired();
        }

        $grantable = RightCatalog::ids($this->accessResolver->grantableCapabilities($employee, $idShop));
        $maxDays = $this->settings->maxTokenLifetimeDays($idShop);
        $values = [
            'name' => $this->trans('Claude of %firstname%', ['%firstname%' => (string) $employee->firstname], self::DOMAIN),
            'preset' => 'read',
            'scopes' => [],
            'lifetime_days' => 0 === $maxDays ? 365 : min(365, $maxDays),
            'allowed_ips' => '',
        ];
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
                return $this->invalidCsrf('mintymcpserver_token_create');
            }

            $preset = (string) $request->request->get('preset', 'custom');
            $presets = RightCatalog::shared()->presets();
            $scopes = isset($presets[$preset])
                // A preset grants what it contains AND what this employee may grant, nothing more.
                ? RightCatalog::ids(RightCatalog::intersect($presets[$preset], RightCatalog::resolve($grantable)))
                : array_values(array_filter(self::arrayInput($request->request, 'scopes'), 'is_string'));
            $values = [
                'name' => (string) $request->request->get('name', ''),
                'preset' => $preset,
                'scopes' => $scopes,
                'lifetime_days' => (int) $request->request->get('lifetime_days', 0),
                'allowed_ips' => (string) $request->request->get('allowed_ips', ''),
            ];

            try {
                $issued = $this->tokenIssuer->issue(
                    $employee,
                    $idShop,
                    $values['name'],
                    $values['scopes'],
                    $values['lifetime_days'],
                    $values['allowed_ips']
                );

                return $this->renderIssuedToken($issued, $idShop);
            } catch (TokenIssueException $e) {
                $error = $this->trans($e->getMessage(), $e->parameters, self::DOMAIN);
            }
        }

        return $this->render('@Modules/mintymcpserver/views/templates/admin/token_form.html.twig', $this->layout('tokens', [
            'layoutTitle' => $this->trans('Connect Claude', [], self::DOMAIN),
            'capabilityGroups' => $this->capabilityGroups($grantable, $this->settings->allowedCapabilities($idShop), $values['scopes']),
            'presets' => $this->presetChoices($grantable),
            'lifetimeChoices' => $this->lifetimeChoices($maxDays),
            'values' => $values,
            'error' => $error,
            'csrfId' => self::CSRF_ID,
            'moduleEnabled' => $this->settings->isEnabled($idShop),
        ]));
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('delete', request.get('_legacy_controller'))", redirectRoute="mintymcpserver_tokens")
     */
    #[AdminSecurity("is_granted('delete', request.get('_legacy_controller'))", redirectRoute: 'mintymcpserver_tokens')]
    public function revokeTokenAction(Request $request, int $tokenId): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
            return $this->invalidCsrf('mintymcpserver_tokens');
        }

        $employee = $this->currentEmployee();
        $token = $this->tokens->findById($tokenId);

        if (null === $token || (!$employee->isSuperAdmin() && $token->idEmployee !== (int) $employee->id)) {
            $this->addFlash('error', $this->trans('This connection does not exist or is not yours.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_tokens');
        }

        $this->tokens->revoke($tokenId, (int) $employee->id);
        // Flashes are rendered with raw_purified: escape the employee-chosen name here.
        $this->addFlash('success', $this->trans(
            '"%name%" is revoked: it stops working at once.',
            ['%name%' => htmlspecialchars($token->name, ENT_QUOTES, 'UTF-8')],
            self::DOMAIN
        ));

        return $this->redirectToRoute('mintymcpserver_tokens');
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function logsAction(Request $request): Response
    {
        $employee = $this->currentEmployee();
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->renderShopSelectionRequired();
        }

        $page = max(1, $request->query->getInt('page', 1));
        $status = (string) $request->query->get('status', '');
        $statuses = array_keys($this->statusLabels());
        if (!in_array($status, $statuses, true)) {
            $status = '';
        }
        $scope = $employee->isSuperAdmin() ? null : (int) $employee->id;

        $this->auditLog->purgeOlderThan($this->settings->logRetentionDays());
        // Only a tool name present in what this employee may see is used as a filter.
        $tools = $this->auditLog->toolNames($idShop, $scope);
        $tool = (string) $request->query->get('tool', '');
        if (!in_array($tool, $tools, true)) {
            $tool = '';
        }
        $result = $this->auditLog->search($idShop, $scope, $status, $page, self::LOGS_PER_PAGE, $tool);

        return $this->render('@Modules/mintymcpserver/views/templates/admin/logs.html.twig', $this->layout('logs', [
            'layoutTitle' => $this->trans('MCP audit log', [], self::DOMAIN),
            'rows' => array_map(static fn (array $row): array => LogRowPresenter::present($row), $result['rows']),
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::LOGS_PER_PAGE)),
            'status' => $status,
            'statuses' => $this->statusLabels(),
            'tool' => $tool,
            'tools' => $tools,
            'isSuperAdmin' => $employee->isSuperAdmin(),
            'retentionDays' => $this->settings->logRetentionDays(),
        ]));
    }

    /**
     * @return array<string, string>
     */
    private function statusLabels(): array
    {
        return [
            'ok' => $this->trans('Done', [], self::DOMAIN),
            'denied' => $this->trans('Refused (rights)', [], self::DOMAIN),
            'invalid' => $this->trans('Invalid request', [], self::DOMAIN),
            'error' => $this->trans('Error', [], self::DOMAIN),
            'rate_limited' => $this->trans('Limit reached', [], self::DOMAIN),
        ];
    }

    /**
     * Translation guidelines of the shop (style, glossary, terms never translated), read by Claude
     * through shop_get_context before it translates or writes texts.
     *
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     * @LegacyDemoRestricted(redirectRoute="mintymcpserver_translation")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    #[DemoRestricted(redirectRoute: 'mintymcpserver_translation')]
    public function translationAction(Request $request): Response
    {
        $employee = $this->currentEmployee();
        $multistore = \Shop::isFeatureActive();
        // "All shops" context: the texts every shop without its own inherits. Writing them needs authority on every shop.
        $allShopsContext = $multistore && $this->adminShopContext()->isAllShopContext();
        $idShop = $allShopsContext ? TranslationGuidelines::ALL_SHOPS : $this->currentShopId();
        if (null === $idShop || ($allShopsContext && !$this->managesEveryShop($employee))) {
            return $this->renderShopSelectionRequired();
        }
        $canEdit = $employee->isSuperAdmin() || $this->permissionChecker->isGranted($employee, Capability::TRANSLATIONS_UPDATE);
        $perShop = $multistore && !$allShopsContext;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
                return $this->invalidCsrf('mintymcpserver_translation');
            }
            if (!$canEdit) {
                $this->addFlash('error', $this->trans('Changing the translation guidelines needs the permission to edit translations (International > Translations) in your employee profile.', [], self::DOMAIN));

                return $this->redirectToRoute('mintymcpserver_translation');
            }

            $values = [];
            $inherited = [];
            $allShops = $this->guidelines->getAllShops();
            foreach (array_keys(TranslationGuidelines::FIELDS) as $field) {
                $text = (string) $request->request->get($field, '');
                // Ticked "use All shops" wins only while the text was left as shown: a typed text becomes the shop's own.
                if ($perShop && $request->request->getBoolean('inherit_' . $field)
                    && in_array(TranslationGuidelines::clean($text), ['', TranslationGuidelines::clean($allShops[$field])], true)
                ) {
                    $inherited[] = $field;
                    continue;
                }
                $values[$field] = $text;
            }

            try {
                $this->guidelines->set($idShop, $values);
                $this->guidelines->inherit($idShop, $inherited);
                $this->addFlash('success', $this->trans('Translation guidelines saved. Claude reads them before its next translation.', [], self::DOMAIN));
            } catch (ToolException $e) {
                $this->addFlash('error', $this->trans('The guidelines are too long: %max% characters at most per field.', ['%max%' => TranslationGuidelines::MAX_LENGTH], self::DOMAIN));
            } catch (\RuntimeException $e) {
                $this->logger->error('Translation guidelines could not be saved: ' . $e->getMessage(), ['id_shop' => $idShop], (int) $employee->id);
                $this->addFlash('error', $this->trans('The translation guidelines could not be saved.', [], self::DOMAIN));
            }

            return $this->redirectToRoute('mintymcpserver_translation');
        }

        $current = $this->guidelines->get($idShop);
        $allShops = $this->guidelines->getAllShops();
        $fields = [];
        foreach (array_keys(TranslationGuidelines::FIELDS) as $field) {
            $fields[] = [
                'name' => $field,
                'label' => $this->trans(TranslationGuidelines::LABELS[$field], [], self::DOMAIN),
                'help' => $this->trans(TranslationGuidelines::HELP[$field], [], self::DOMAIN),
                'value' => $current[$field],
                'inherited' => $perShop && !$this->guidelines->hasOwnValue($idShop, $field),
                'allShopsValue' => $allShops[$field],
            ];
        }

        return $this->render('@Modules/mintymcpserver/views/templates/admin/translation.html.twig', $this->layout('translation', [
            'layoutTitle' => $this->trans('Translation guidelines', [], self::DOMAIN),
            'fields' => $fields,
            'canEdit' => $canEdit,
            'multistore' => $perShop,
            'allShopsContext' => $allShopsContext,
            'maxLength' => TranslationGuidelines::MAX_LENGTH,
            'csrfId' => self::CSRF_ID,
        ]));
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('update', request.get('_legacy_controller'))", redirectRoute="mintymcpserver_tokens")
     */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", redirectRoute: 'mintymcpserver_tokens')]
    public function settingsAction(Request $request): Response
    {
        $employee = $this->currentEmployee();
        if (!$employee->isSuperAdmin()) {
            $this->addFlash('error', $this->trans('Only a super administrator can change the MCP settings.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_tokens');
        }

        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->renderShopSelectionRequired();
        }

        if ($request->isMethod('POST')) {
            // The login page can also be opened from the Connections page: go back there, never to a free URL.
            $returnRoute = ReturnRoute::resolve($request->request->get('return_to'));
            if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
                return $this->invalidCsrf($returnRoute);
            }

            $loginPageAction = (string) $request->request->get('login_page_action', '');
            if ('' !== $loginPageAction) {
                return $this->changeLoginPage($loginPageAction, (string) $request->request->get('login_page_duration', ''), $idShop, $employee, $returnRoute);
            }

            $proxies = IpMatcher::parseList((string) $request->request->get('trusted_proxies', ''));
            $invalidProxies = array_values(array_filter($proxies, static fn (string $rule): bool => !IpMatcher::isValidRule($rule)));
            if ([] !== $invalidProxies) {
                $this->addFlash('error', $this->trans('Invalid IP address or range: %rule%', ['%rule%' => implode(', ', $invalidProxies)], self::DOMAIN));

                return $this->redirectToRoute('mintymcpserver_settings');
            }

            $extraHostsRaw = (string) $request->request->get('oauth_extra_hosts', '');
            $extraHosts = ModuleSettings::parseHosts($extraHostsRaw);
            $rejectedHosts = array_values(array_filter(
                preg_split('/[\s,;]+/', strtolower($extraHostsRaw)) ?: [],
                static fn (string $host): bool => '' !== $host && !in_array($host, $extraHosts, true)
            ));
            if ([] !== $rejectedHosts) {
                $this->addFlash('error', $this->trans('Invalid domain name: %host% (write only the domain, for example app.example.com).', ['%host%' => implode(', ', $rejectedHosts)], self::DOMAIN));

                return $this->redirectToRoute('mintymcpserver_settings');
            }

            $preset = (string) $request->request->get('preset', 'custom');
            // Built-in rights come from the preset or the boxes; module rights have their own boxes, never set by a preset.
            $catalog = RightCatalog::shared();
            $presets = $catalog->presets();
            $capabilities = array_merge(
                RightCatalog::onlyBuiltIn($presets[$preset] ?? $catalog->fromValues(self::arrayInput($request->request, 'capabilities'))),
                RightCatalog::onlyExtensions($catalog->fromValues(self::arrayInput($request->request, 'extension_rights')))
            );

            $shopContext = $this->adminShopContext();
            $saved = $this->settings->saveTrustedProxies($proxies);
            $saved = $this->settings->saveOAuth(
                $request->request->getBoolean('oauth_enabled'),
                $request->request->getBoolean('oauth_allow_claude'),
                $request->request->getBoolean('oauth_allow_local'),
                $extraHosts,
                \Shop::isFeatureActive() ? $shopContext->getShopGroupId() : null,
                \Shop::isFeatureActive() ? $idShop : null
            ) && $saved;
            $saved = $this->settings->saveOAuthEmailCode(
                $request->request->getBoolean('oauth_email_code'),
                \Shop::isFeatureActive() ? $shopContext->getShopGroupId() : null,
                \Shop::isFeatureActive() ? $idShop : null
            ) && $saved;
            $saved = $this->saveProfileAccess(array_map('intval', self::arrayInput($request->request, 'profiles'))) && $saved;
            $saved = $this->settings->saveCompactToolList(
                $request->request->getBoolean('compact_tools'),
                \Shop::isFeatureActive() ? $shopContext->getShopGroupId() : null,
                \Shop::isFeatureActive() ? $idShop : null
            ) && $saved;
            $saved = $this->settings->save(
                $request->request->getBoolean('enabled'),
                $capabilities,
                max(1, min(10000, $request->request->getInt('rate_limit', ModuleSettings::DEFAULT_RATE_LIMIT))),
                max(1, min(3650, $request->request->getInt('log_retention_days', ModuleSettings::DEFAULT_LOG_RETENTION_DAYS))),
                max(0, min(3650, $request->request->getInt('max_token_days', ModuleSettings::DEFAULT_MAX_TOKEN_DAYS))),
                \Shop::isFeatureActive() ? $shopContext->getShopGroupId() : null,
                \Shop::isFeatureActive() ? $idShop : null
            ) && $saved;

            $saved
                ? $this->addFlash('success', $this->trans('Settings saved. They apply to existing connections on their next call.', [], self::DOMAIN))
                : $this->addFlash('error', $this->trans('The settings could not be saved.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_settings');
        }

        $allowed = RightCatalog::ids($this->settings->allowedCapabilities($idShop));
        $groupLabels = $this->groupLabels();
        $groups = [];
        $extensionGroups = [];
        foreach (RightCatalog::shared()->all() as $capability) {
            $item = $this->rightItem($capability, in_array($capability->id(), $allowed, true), null);
            $group = $capability->group();
            if ($capability instanceof ExtensionRight) {
                // One block per module, outside the presets: the administrator opens them one by one.
                $extensionGroups[$group]['label'] = $capability->groupLabel();
                $extensionGroups[$group]['sublabel'] = $capability->module();
                $extensionGroups[$group]['items'][] = $item;
            } else {
                $groups[$group]['label'] = $groupLabels[$group] ?? $group;
                $groups[$group]['sublabel'] = null;
                $groups[$group]['items'][] = $item;
            }
        }
        $mailer = $this->loginCodeMailer();

        return $this->render('@Modules/mintymcpserver/views/templates/admin/settings.html.twig', $this->layout('settings', [
            'layoutTitle' => $this->trans('MCP settings', [], self::DOMAIN),
            'enabled' => $this->settings->isEnabled($idShop),
            'groups' => array_values($groups),
            'extensionGroups' => array_values($extensionGroups),
            'compactTools' => $this->settings->isCompactToolList($idShop),
            'rateLimit' => $this->settings->rateLimitPerMinute($idShop),
            'logRetentionDays' => $this->settings->logRetentionDays(),
            'maxTokenDays' => $this->settings->maxTokenLifetimeDays($idShop),
            'trustedProxies' => implode(', ', $this->settings->trustedProxies()),
            'suggestedProxy' => $this->suggestedProxy($request),
            'presetChoices' => $this->presetChoices(Capability::toValues(Capability::cases())),
            // Presets only set built-in rights: module rights do not change which preset is shown.
            'currentPreset' => $this->matchingPreset($this->settings->allowedCapabilities($idShop)),
            'profiles' => $this->profilesWithAccess(),
            'oauthEnabled' => $this->settings->isOAuthEnabled($idShop),
            'oauthAllowClaude' => $this->settings->oauthAllowsClaude(),
            'oauthAllowLocal' => $this->settings->oauthAllowsLocalApps(),
            'oauthExtraHosts' => implode(', ', $this->settings->oauthExtraRedirectHosts()),
            'oauthEmailCode' => $this->settings->oauthRequiresEmailCode($idShop),
            'mailsEnabled' => $mailer->canSend($idShop),
            'employeeEmail' => (string) $employee->email,
            'loginPage' => $this->presentLoginPage($idShop),
            'loginPageDurations' => $this->loginPageDurationChoices(),
            'multistore' => \Shop::isFeatureActive(),
            'csrfId' => self::CSRF_ID,
        ]));
    }

    /**
     * Sends the login code e-mail, with a sample code, to the super administrator who asks, so that
     * a broken mail setup shows here and not on the login page. Only to their own address, once a
     * minute, logged in the audit log.
     *
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('update', request.get('_legacy_controller'))", redirectRoute="mintymcpserver_tokens")
     */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", redirectRoute: 'mintymcpserver_tokens')]
    public function testEmailAction(Request $request): Response
    {
        $employee = $this->currentEmployee();
        if (!$employee->isSuperAdmin()) {
            $this->addFlash('error', $this->trans('Only a super administrator can change the MCP settings.', [], self::DOMAIN));

            return $this->redirectToRoute('mintymcpserver_tokens');
        }
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
            return $this->invalidCsrf(ReturnRoute::SETTINGS);
        }
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->renderShopSelectionRequired();
        }

        $mailer = $this->loginCodeMailer();
        $result = (new LoginCodeTestMailer($mailer, $this->auditLog))->send(
            $employee,
            $idShop,
            (int) $employee->id_lang,
            $this->trans('[Test] Your code to connect an application to the shop', [], self::DOMAIN),
            $this->trans('Test sent from the back office: the code below works nowhere.', [], self::DOMAIN),
            $request->getClientIp()
        );
        $email = (string) $employee->email;
        $message = match ($result) {
            TestMailResult::SENT => $this->trans('The shop handed the test e-mail to the mail server, for %email%. Check that it arrives (and the spam folder).', ['%email%' => $email], self::DOMAIN),
            TestMailResult::TOO_SOON => $this->trans('A test e-mail was sent less than a minute ago. Wait a minute, then try again.', [], self::DOMAIN),
            TestMailResult::NO_ADDRESS => $this->trans('Your employee account has no valid e-mail address.', [], self::DOMAIN),
            TestMailResult::MAILS_DISABLED => $this->trans('E-mails are switched off in Advanced Parameters > E-mail: nobody can finish a login until they are switched on.', [], self::DOMAIN),
            TestMailResult::FAILED => $mailer->usesPhpMail($idShop)
                ? $this->trans('The e-mail could not be sent. The shop uses the PHP mail() function, often missing or blocked on servers: set an SMTP server in Advanced Parameters > E-mail.', [], self::DOMAIN)
                : $this->trans('The e-mail could not be sent. Check the SMTP settings in Advanced Parameters > E-mail, and the PrestaShop logs.', [], self::DOMAIN),
        };
        // Shown next to the button (the template escapes it), not in the page flashes.
        $this->addFlash('mintymcpserver_test_email', ['ok' => $result->isSent(), 'message' => $message]);

        return $this->redirect($this->generateUrl(ReturnRoute::SETTINGS) . '#mintymcpserver-email-code');
    }

    /**
     * Ready-made sets of rights, each limited to what the current employee can grant.
     *
     * @param list<string> $grantable
     *
     * @return list<array{value: string, label: string, help: string, available: int}>
     */
    private function presetChoices(array $grantable): array
    {
        $help = [
            'read' => $this->trans('Claude can look at products, customers (without personal data), orders, vouchers, sales figures and the site content. It cannot change anything.', [], self::DOMAIN),
            'catalog' => $this->trans('Read access, plus creating and changing products, photos, categories, CMS pages, PrettyBlocks content and vouchers.', [], self::DOMAIN),
            'full' => $this->trans('Everything your PrestaShop account is allowed to do: catalog, content, customers and addresses, orders, vouchers, statistics.', [], self::DOMAIN),
        ];
        $labels = $this->presetLabels();

        $choices = [];
        foreach (RightCatalog::shared()->presets() as $key => $capabilities) {
            $choices[] = [
                'value' => $key,
                'label' => $labels[$key],
                'help' => $help[$key],
                'available' => count(array_intersect(RightCatalog::ids($capabilities), $grantable)),
            ];
        }

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function presetLabels(): array
    {
        return [
            'read' => $this->trans('Look only', [], self::DOMAIN),
            'catalog' => $this->trans('Manage the catalog, content and promotions', [], self::DOMAIN),
            'full' => $this->trans('Everything I am allowed to do', [], self::DOMAIN),
        ];
    }

    private function rightsSummary(): RightsSummary
    {
        if (null === $this->rightsSummary) {
            $catalog = RightCatalog::shared();
            $groupLabels = $this->groupLabels();
            foreach ($catalog->extensions() as $right) {
                $groupLabels[$right->group()] ??= $right->groupLabel();
            }
            // In a list of connections, "Everything I am allowed to do" would speak for the viewer, not the owner.
            $presetLabels = ['full' => $this->trans('All rights', [], self::DOMAIN)] + $this->presetLabels();
            $this->rightsSummary = new RightsSummary($catalog->all(), $catalog->presets(), $presetLabels, $groupLabels, [
                'read' => $this->trans('view', [], self::DOMAIN),
                'create' => $this->trans('create', [], self::DOMAIN),
                'update' => $this->trans('edit', [], self::DOMAIN),
                'delete' => $this->trans('delete', [], self::DOMAIN),
            ]);
        }

        return $this->rightsSummary;
    }

    /**
     * @param list<RightInterface> $capabilities
     */
    private function matchingPreset(array $capabilities): string
    {
        $values = RightCatalog::ids(RightCatalog::onlyBuiltIn($capabilities));
        sort($values);
        foreach (Capability::presets() as $key => $preset) {
            $expected = Capability::toValues($preset);
            sort($expected);
            if ($expected === $values) {
                return $key;
            }
        }

        return 'custom';
    }

    /**
     * Profiles allowed to use Claude = profiles with access to this page (core permission system).
     *
     * @return list<array{id: int, name: string, allowed: bool}>
     */
    private function profilesWithAccess(): array
    {
        $profiles = [];
        foreach (\Profile::getProfiles((int) \Context::getContext()->language->id) as $profile) {
            $idProfile = (int) $profile['id_profile'];
            if ($idProfile === (int) _PS_ADMIN_PROFILE_) {
                continue;
            }
            $profiles[] = [
                'id' => $idProfile,
                'name' => (string) $profile['name'],
                'allowed' => \Access::isGranted(EmployeePermissionChecker::MCP_TAB_ROLE, $idProfile),
            ];
        }

        return $profiles;
    }

    /**
     * Grants or removes view/add/delete on this page through the core Access API (same effect as
     * Advanced Parameters > Team > Permissions for this single page).
     *
     * @param list<int> $allowedProfiles
     */
    private function saveProfileAccess(array $allowedProfiles): bool
    {
        $idTab = (int) \Tab::getIdFromClassName(self::ADMIN_TAB);
        if ($idTab <= 0) {
            return false;
        }

        $access = new \Access();
        foreach ($this->profilesWithAccess() as $profile) {
            $allowed = in_array($profile['id'], $allowedProfiles, true);
            if ($allowed === $profile['allowed']) {
                continue;
            }
            foreach (['view', 'add', 'delete'] as $permission) {
                $access->updateLgcAccess($profile['id'], $idTab, $permission, $allowed, false);
            }
        }

        return true;
    }

    /**
     * When the back office itself is reached through a reverse proxy, propose its private range.
     */
    private function suggestedProxy(Request $request): ?string
    {
        $remote = (string) $request->server->get('REMOTE_ADDR', '');
        if ('' === (string) $request->server->get('HTTP_X_FORWARDED_FOR', '')) {
            return null;
        }
        foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8'] as $range) {
            if (IpMatcher::matches($remote, $range) && !in_array($range, $this->settings->trustedProxies(), true)) {
                return $range;
            }
        }

        return null;
    }

    /**
     * Checks a shop owner can understand, each with what to do when it fails.
     *
     * @return list<array{ok: bool, label: string, fix: ?string}>
     */
    private function diagnostics(int $idShop, \Employee $employee): array
    {
        $grantable = $this->accessResolver->grantableCapabilities($employee, $idShop);

        return array_merge([
            [
                'ok' => $this->settings->isEnabled($idShop),
                'label' => $this->trans('The MCP server is switched on', [], self::DOMAIN),
                'fix' => $this->trans('A super administrator switches it on in the Settings tab.', [], self::DOMAIN),
            ],
            [
                'ok' => (bool) \Configuration::get('PS_SSL_ENABLED', null, null, $idShop),
                'label' => $this->trans('The shop uses HTTPS', [], self::DOMAIN),
                'fix' => $this->trans('Enable SSL in Shop Parameters > General: without HTTPS the access key travels unencrypted.', [], self::DOMAIN),
            ],
            [
                'ok' => OAuthUrls::forShop($idShop)->friendlyUrls(),
                'label' => $this->trans('Friendly URLs are enabled', [], self::DOMAIN),
                'fix' => $this->trans('Enable them in Shop Parameters > Traffic & SEO: connecting Claude with the back-office account needs them.', [], self::DOMAIN),
            ],
            [
                'ok' => [] !== $grantable,
                'label' => $this->trans('You have rights to give to Claude', [], self::DOMAIN),
                'fix' => $this->trans('A super administrator allows rights in the Settings tab, and your profile needs the matching permissions.', [], self::DOMAIN),
            ],
        ], $this->loginPageDiagnostics($idShop));
    }

    /**
     * E-mail code: only when employees connect with their back-office account.
     *
     * @return list<array{ok: bool, label: string, fix: ?string}>
     */
    private function loginPageDiagnostics(int $idShop): array
    {
        if (!$this->settings->isOAuthEnabled($idShop)) {
            return [];
        }

        // The state of the login page itself is shown in the "Connect Claude" block, with its buttons.
        $checks = [];
        if ($this->settings->oauthRequiresEmailCode($idShop)) {
            $checks[] = [
                'ok' => $this->loginCodeMailer()->canSend($idShop),
                'label' => $this->trans('The shop can send the login code by e-mail', [], self::DOMAIN),
                'fix' => $this->trans('E-mails are switched off in Advanced Parameters > E-mail: nobody can finish a login. Switch them on, or turn off the e-mail code in the Settings tab.', [], self::DOMAIN),
            ];
        }

        return $checks;
    }

    /**
     * @return array{open: bool, always: bool, status: string}
     */
    private function presentLoginPage(int $idShop): array
    {
        $now = time();
        $state = $this->settings->loginPage($idShop);
        $status = match (true) {
            $state->alwaysOpen => $this->trans('The login page is always open', [], self::DOMAIN),
            $state->isOpen($now) => $this->trans('The login page is open until %time% (%minutes% min left)', [
                '%time%' => date('H:i', $state->openUntil),
                '%minutes%' => (int) ceil(($state->remainingSeconds($now) ?? 0) / 60),
            ], self::DOMAIN),
            default => $this->trans('The login page is closed: it answers "page not found"', [], self::DOMAIN),
        };

        return ['open' => $state->isOpen($now), 'always' => $state->alwaysOpen, 'status' => $status];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function loginPageDurationChoices(): array
    {
        $choices = [];
        foreach (LoginPageState::DURATIONS as $minutes) {
            $choices[] = [
                'value' => (string) $minutes,
                'label' => $minutes < 60
                    ? $this->trans('%minutes% minutes', ['%minutes%' => $minutes], self::DOMAIN)
                    : $this->trans('%hours% h', ['%hours%' => intdiv($minutes, 60)], self::DOMAIN),
            ];
        }
        $choices[] = ['value' => LoginPageState::ALWAYS, 'label' => $this->trans('Always open', [], self::DOMAIN)];

        return $choices;
    }

    private function changeLoginPage(string $action, string $duration, int $idShop, \Employee $employee, string $returnRoute): RedirectResponse
    {
        $now = time();
        if (!in_array($action, ['open', 'close'], true)) {
            return $this->redirectToRoute($returnRoute);
        }
        if ('close' === $action) {
            $state = LoginPageState::closed();
        } elseif (LoginPageState::ALWAYS === $duration) {
            $state = LoginPageState::alwaysOpen();
        } else {
            try {
                $state = LoginPageState::openFor('' === $duration ? LoginPageState::DEFAULT_DURATION : (int) $duration, $now);
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $this->trans('Choose how long the login page stays open.', [], self::DOMAIN));

                return $this->redirectToRoute($returnRoute);
            }
        }

        $shopContext = $this->adminShopContext();
        $saved = $this->settings->saveLoginPage(
            $state,
            \Shop::isFeatureActive() ? $shopContext->getShopGroupId() : null,
            \Shop::isFeatureActive() ? $idShop : null
        );
        if (!$saved) {
            $this->addFlash('error', $this->trans('The settings could not be saved.', [], self::DOMAIN));

            return $this->redirectToRoute($returnRoute);
        }

        $this->auditLog->add(new AuditEntry(
            null,
            (int) $employee->id,
            $idShop,
            'oauth.login_page',
            AuditEntry::STATUS_OK,
            match (true) {
                $state->alwaysOpen => 'Login page set to always open',
                $state->isOpen($now) => sprintf('Login page opened until %s', date('Y-m-d H:i', $state->openUntil)),
                default => 'Login page closed',
            },
            null,
            0,
            null
        ));
        $this->addFlash('success', $this->presentLoginPage($idShop)['status']);

        return $this->redirectToRoute($returnRoute);
    }

    private function serverName(int $idShop): string
    {
        return \Tools::str2url((string) \Configuration::get('PS_SHOP_NAME', null, null, $idShop)) ?: 'prestashop';
    }

    private function renderIssuedToken(IssuedToken $issued, int $idShop): Response
    {
        $endpoint = $this->endpointUrl($idShop);
        $serverName = $this->serverName($idShop);
        $authorization = 'Bearer ' . $issued->plainSecret;

        $desktopConfig = [
            'mcpServers' => [
                $serverName => [
                    'command' => 'npx',
                    'args' => ['-y', 'mcp-remote@latest', $endpoint, '--header', 'Authorization:${MCP_AUTHORIZATION}'],
                    'env' => ['MCP_AUTHORIZATION' => $authorization],
                ],
            ],
        ];

        $response = $this->render('@Modules/mintymcpserver/views/templates/admin/token_created.html.twig', $this->layout('tokens', [
            'layoutTitle' => $this->trans('Access created', [], self::DOMAIN),
            'token' => $issued->token,
            'secret' => $issued->plainSecret,
            'endpointUrl' => $endpoint,
            'claudeCodeCommand' => sprintf(
                'claude mcp add --transport http --scope user %s %s --header "Authorization: %s"',
                $serverName,
                $endpoint,
                $authorization
            ),
            'claudeDesktopConfig' => (string) json_encode($desktopConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'serverName' => $serverName,
            'scopes' => array_map(fn (RightInterface $capability): string => $this->rightLabel($capability), $issued->token->scopes),
        ]));

        // The secret is in this page only: never cache it anywhere.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function layout(string $activeTab, array $parameters): array
    {
        return $parameters + [
            'activeTab' => $activeTab,
            'showSettingsTab' => $this->currentEmployee()->isSuperAdmin(),
            'enableSidebar' => true,
            'assetVersions' => AssetVersions::forModule(AssetVersions::moduleDir()),
        ];
    }

    private function managesEveryShop(\Employee $employee): bool
    {
        foreach (\Shop::getShops(false, null, true) as $idShop) {
            if (!$this->permissionChecker->canAccessShop($employee, (int) $idShop)) {
                return false;
            }
        }

        return true;
    }

    private function renderShopSelectionRequired(): Response
    {
        return $this->render('@Modules/mintymcpserver/views/templates/admin/select_shop.html.twig', $this->layout('tokens', [
            'layoutTitle' => $this->trans('MCP for Claude', [], self::DOMAIN),
        ]));
    }

    private function invalidCsrf(string $route): RedirectResponse
    {
        $this->addFlash('error', $this->trans('Invalid security token, please try again.', [], self::DOMAIN));

        return $this->redirectToRoute($route);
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

    /**
     * Tokens are bound to one shop: in multistore, a single shop must be selected.
     */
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

    /**
     * The same URL as the OAuth protected resource: Claude compares them.
     */
    private function endpointUrl(int $idShop): string
    {
        return OAuthUrls::forShop($idShop)->resource();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentToken(Token $token, \DateTimeImmutable $now, \Employee $viewer): array
    {
        $status = match (true) {
            $token->isRevoked() => 'revoked',
            $token->isExpired($now) => 'expired',
            default => 'active',
        };

        return [
            'id' => $token->id,
            'name' => $token->name,
            'prefix' => $token->prefix,
            'employee' => $token->employeeName,
            'isMine' => $token->idEmployee === (int) $viewer->id,
            'scopes' => array_map(fn (RightInterface $capability): string => $this->rightLabel($capability), $token->scopes),
            'rights' => $this->rightsSummary()->summarize($token->scopes),
            'allowedIps' => $token->allowedIps,
            'expiresAt' => AdminDate::format($token->expiresAt),
            'lastUsedAt' => AdminDate::format($token->lastUsedAt),
            'lastUsedIp' => $token->lastUsedIp,
            'createdAt' => AdminDate::format($token->createdAt),
            'status' => $status,
            'oauth' => $token->isOAuth(),
        ];
    }

    /**
     * @param list<string> $grantable
     * @param list<RightInterface> $allowedBySettings
     * @param list<string> $selected
     *
     * @return list<array{label: string, sublabel: ?string, items: list<array<string, mixed>>}>
     */
    private function capabilityGroups(array $grantable, array $allowedBySettings, array $selected): array
    {
        $allowed = RightCatalog::ids($allowedBySettings);
        $labels = $this->groupLabels();
        $catalog = RightCatalog::shared();
        $groups = [];

        foreach ($catalog->all() as $capability) {
            $reason = null;
            if (!in_array($capability->id(), $allowed, true)) {
                // A module right the administrator has not opened is not worth a greyed line.
                if ($capability instanceof ExtensionRight) {
                    continue;
                }
                $reason = $this->trans('Disabled by the administrator', [], self::DOMAIN);
            } elseif (!in_array($capability->id(), $grantable, true)) {
                $reason = $this->trans('Your PrestaShop profile does not have this permission', [], self::DOMAIN);
            }

            $group = $capability->group();
            $groups[$group]['label'] = $labels[$group] ?? $catalog->groupLabel($group) ?? $group;
            $groups[$group]['sublabel'] = null;
            $groups[$group]['items'][] = $this->rightItem($capability, in_array($capability->id(), $selected, true), $reason);
        }

        return array_values($groups);
    }

    /**
     * One box of a rights list.
     *
     * @return array{value: string, label: string, checked: bool, sensitive: bool, title: string, available: bool, reason: ?string}
     */
    private function rightItem(RightInterface $right, bool $checked, ?string $unavailableReason): array
    {
        return [
            'value' => $right->id(),
            'label' => $this->rightLabel($right),
            'checked' => $checked && null === $unavailableReason,
            'sensitive' => SensitiveRight::isHighlighted($right),
            'title' => $this->trans('PrestaShop permission: %permission%', ['%permission%' => $right->tabClassName() . ' / ' . $right->permission()], self::DOMAIN),
            'available' => null === $unavailableReason,
            'reason' => $unavailableReason,
        ];
    }

    private function loginCodeMailer(): LoginCodeMailer
    {
        return new LoginCodeMailer($this->logger);
    }

    /**
     * Built-in labels are translated here; a module passes its labels already translated.
     */
    private function rightLabel(RightInterface $right): string
    {
        return $right instanceof ExtensionRight ? $right->label() : $this->trans($right->label(), [], self::DOMAIN);
    }

    /**
     * @return array<string, string>
     */
    private function groupLabels(): array
    {
        return [
            'products' => $this->trans('Products', [], self::DOMAIN),
            'customers' => $this->trans('Customers', [], self::DOMAIN),
            'cart_rules' => $this->trans('Promotions', [], self::DOMAIN),
            'orders' => $this->trans('Orders', [], self::DOMAIN),
            'stats' => $this->trans('Statistics', [], self::DOMAIN),
            'content' => $this->trans('Site content', [], self::DOMAIN),
            'stock' => $this->trans('Stock', [], self::DOMAIN),
            'seo' => $this->trans('SEO and AI visibility', [], self::DOMAIN),
            'shop' => $this->trans('Modules, theme and performance', [], self::DOMAIN),
        ];
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function lifetimeChoices(int $maxDays): array
    {
        $choices = [];
        foreach (self::LIFETIME_CHOICES as $days) {
            if (0 === $maxDays || $days <= $maxDays) {
                $choices[] = ['value' => $days, 'label' => $this->trans('%days% days', ['%days%' => $days], self::DOMAIN)];
            }
        }
        if ($maxDays > 0 && !in_array($maxDays, self::LIFETIME_CHOICES, true)) {
            $choices[] = ['value' => $maxDays, 'label' => $this->trans('%days% days', ['%days%' => $maxDays], self::DOMAIN)];
        }
        if (0 === $maxDays) {
            $choices[] = ['value' => 0, 'label' => $this->trans('Never expires', [], self::DOMAIN)];
        }

        return $choices;
    }
}

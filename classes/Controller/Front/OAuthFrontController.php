<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Front;

use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\Http\OutputGuard;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\OAuth\OAuthFactory;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;

/**
 * Base of the OAuth endpoints. Like the MCP endpoint, these are API endpoints, not storefront pages:
 * FrontController::init() is skipped (no visitor cookie or cart, no maintenance page, no theme
 * layout, no canonical redirection to a language URL).
 */
abstract class OAuthFrontController extends \ModuleFrontController
{
    protected const JSON_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->ajax = true;
        $this->content_only = true;
        $this->display_header = false;
        $this->display_footer = false;
    }

    /**
     * Plain translated text, as on PrestaShop 9. PrestaShop 8 HTML-escapes the result of
     * Controller::trans(), so a text passed to a template (which escapes it again) would show
     * entities such as "&gt;".
     *
     * @param array<int|string, mixed> $parameters
     */
    protected function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return \Context::getContext()->getTranslator()->trans($id, $parameters, $domain, $locale);
    }

    public function init(): void
    {
        OutputGuard::start();
        \Controller::init();
    }

    public function initContent(): void
    {
    }

    public function displayAjax(): void
    {
        ini_set('serialize_precision', '-1');

        try {
            $response = $this->handle(new OAuthFactory(), (int) $this->context->shop->id);
        } catch (OAuthException $e) {
            $response = HttpResponse::json($e->httpStatus, $e->toArray(), self::JSON_HEADERS);
        } catch (\Throwable $e) {
            $reference = bin2hex(random_bytes(4));
            (new ModuleLogger())->error('OAuth endpoint failure: ' . $e->getMessage(), [
                'reference' => $reference,
                'controller' => static::class,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $response = HttpResponse::json(500, [
                'error' => 'server_error',
                'error_description' => sprintf('The shop could not process the request (reference %s). The administrator will find it in Advanced Parameters > Logs.', $reference),
            ], self::JSON_HEADERS);
        }

        $this->emit($response);
    }

    abstract protected function handle(OAuthFactory $factory, int $idShop): HttpResponse;

    protected function urls(int $idShop): OAuthUrls
    {
        return OAuthUrls::forShop($idShop);
    }

    protected function clientIp(): string
    {
        return McpServerFactory::clientIp();
    }

    protected function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    protected function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $_SERVER[$key] ?? null;
        if (!is_string($value) && 'Authorization' === $name) {
            $value = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        }

        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * Form fields of a POST request, without the routing parameters PrestaShop adds to $_GET.
     *
     * @return array<string, mixed>
     */
    protected function postFields(): array
    {
        return array_filter($_POST, static fn (mixed $value, mixed $key): bool => is_string($key), ARRAY_FILTER_USE_BOTH);
    }

    protected function methodNotAllowed(string $allowed): HttpResponse
    {
        return HttpResponse::json(405, ['error' => 'invalid_request', 'error_description' => 'Method not allowed.'], ['Allow' => $allowed] + self::JSON_HEADERS);
    }

    protected function emit(HttpResponse $response): void
    {
        OutputGuard::discard();

        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $response->body;
    }
}

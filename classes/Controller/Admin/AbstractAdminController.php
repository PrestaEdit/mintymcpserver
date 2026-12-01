<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

use Mintfull\MintyMcpServer\Controller\Admin\Compat\BaseAdminController;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Common base of the back-office controllers, on PrestaShop 8 and 9.
 *
 * PrestaShop 9 controllers extend PrestaShopAdminController (context services, trans() with the
 * Symfony argument order); PrestaShop 8 ones extend FrameworkBundleAdminController (legacy context,
 * trans($key, $domain, $parameters)). The methods below give one API over both.
 *
 * Access checks: PrestaShop 9 reads the #[AdminSecurity] / #[DemoRestricted] attributes, PrestaShop 8
 * the @LegacyAdminSecurity / @LegacyDemoRestricted annotations (see Compat/). Every action carries both.
 */
abstract class AbstractAdminController extends BaseAdminController
{
    /**
     * Translation with the Symfony argument order (PrestaShop 9), on both versions.
     *
     * PrestaShop 8 declares trans($key, $domain, array $parameters = []), PrestaShop 9
     * trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string.
     * Untyped parameters and a string return keep this override compatible with both, and the calls
     * stay $this->trans(...), which the back-office translation extractor looks for.
     *
     * @param string $id
     * @param array<int|string, mixed> $parameters
     * @param string|null $domain
     * @param string|null $locale
     */
    // @phpstan-ignore method.childParameterType, method.childParameterType (PrestaShop 8 parent has another argument order)
    protected function trans($id, $parameters = [], $domain = null, $locale = null): string
    {
        // The legacy context holds the Symfony translator on both versions (the PrestaShop 8
        // controller service locator has none).
        return \Context::getContext()->getTranslator()->trans((string) $id, (array) $parameters, $domain, $locale);
    }

    /**
     * An array field of the request (checkboxes named "field[]"), [] when absent or not an array.
     *
     * ParameterBag::all($key) only exists from Symfony 5 (PrestaShop 9): on PrestaShop 8 the key is
     * ignored and the whole bag comes back.
     *
     * @return array<int|string, mixed>
     */
    protected static function arrayInput(ParameterBag $bag, string $key): array
    {
        $value = $bag->all()[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    protected function adminShopContext(): AdminShopContext
    {
        if (self::onPrestaShop9()) {
            /* @phpstan-ignore-next-line method.notFound (PrestaShop 9 only) */
            return AdminShopContext::fromShopContext($this->getShopContext());
        }

        return AdminShopContext::fromLegacyContext();
    }

    /**
     * Id of the employee logged in the back office, 0 when there is none.
     */
    protected function contextEmployeeId(): int
    {
        if (self::onPrestaShop9()) {
            /* @phpstan-ignore-next-line method.notFound (PrestaShop 9 only) */
            $employee = $this->getEmployeeContext()->getEmployee();

            return null === $employee ? 0 : (int) $employee->getId();
        }

        $employee = \Context::getContext()->employee;

        return $employee instanceof \Employee ? (int) $employee->id : 0;
    }

    private static function onPrestaShop9(): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType (always true or always false, depending on the core analysed)
        return is_a(BaseAdminController::class, 'PrestaShopBundle\Controller\Admin\PrestaShopAdminController', true);
    }
}

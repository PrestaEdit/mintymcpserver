<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin\Compat;

/*
 * Docblock annotation @LegacyDemoRestricted, read by the annotation reader of the back office.
 *
 * PrestaShop 8 checks access with annotations: this is then PrestaShopBundle\Security\Annotation\DemoRestricted.
 * PrestaShop 9 checks access with the #[DemoRestricted] attribute placed next to it, but still parses docblock
 * annotations (and has no annotation class for every check): this is then an annotation that does
 * nothing, so the check is not run twice and the docblock stays valid.
 */
if (!class_exists(\PrestaShopBundle\Controller\Admin\PrestaShopAdminController::class)) {
    // @phpstan-ignore class.notFound (PrestaShop 8 class, analysed on PrestaShop 9 too)
    class_alias(\PrestaShopBundle\Security\Annotation\DemoRestricted::class, LegacyDemoRestricted::class);
} elseif (!class_exists(LegacyDemoRestricted::class, false)) {
    /**
     * @Annotation
     */
    final class LegacyDemoRestricted
    {
        /**
         * Receives the annotation arguments, which PrestaShop 9 does not use.
         *
         * @param array<string, mixed> $values
         */
        // @phpstan-ignore constructor.unusedParameter
        public function __construct(array $values = [])
        {
        }
    }
}

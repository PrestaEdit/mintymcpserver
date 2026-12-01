<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin\Compat;

/*
 * Base class of the back-office controllers, picked when this file is first loaded:
 * PrestaShopAdminController on PrestaShop 9, FrameworkBundleAdminController on PrestaShop 8.
 * AbstractAdminController smooths over the differences between the two.
 */
if (class_exists(\PrestaShopBundle\Controller\Admin\PrestaShopAdminController::class)) {
    class_alias(\PrestaShopBundle\Controller\Admin\PrestaShopAdminController::class, BaseAdminController::class);
} else {
    class_alias(\PrestaShopBundle\Controller\Admin\FrameworkBundleAdminController::class, BaseAdminController::class);
}

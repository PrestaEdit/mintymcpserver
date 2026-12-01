<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

/**
 * The shop context of a back-office request, read the same way on PrestaShop 8 and 9.
 */
final class AdminShopContext
{
    public function __construct(
        private readonly bool $singleShop,
        private readonly bool $allShops,
        private readonly int $id,
        private readonly int $shopGroupId,
    ) {
    }

    /**
     * PrestaShop 9: the ShopContext service of the controller.
     */
    public static function fromShopContext(object $shopContext): self
    {
        /* @phpstan-ignore-next-line method.notFound (PrestaShop 9 ShopContext) */
        return new self($shopContext->isSingleShopContext(), $shopContext->isAllShopContext(), (int) $shopContext->getId(), (int) $shopContext->getShopGroupId());
    }

    /**
     * PrestaShop 8: the legacy shop context, set by the back office for Symfony pages too.
     */
    public static function fromLegacyContext(): self
    {
        $context = \Shop::getContext();

        return new self(
            \Shop::CONTEXT_SHOP === $context,
            \Shop::CONTEXT_ALL === $context,
            (int) \Shop::getContextShopID(),
            (int) \Shop::getContextShopGroupID()
        );
    }

    public function isSingleShopContext(): bool
    {
        return $this->singleShop;
    }

    public function isAllShopContext(): bool
    {
        return $this->allShops;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getShopGroupId(): int
    {
        return $this->shopGroupId;
    }
}

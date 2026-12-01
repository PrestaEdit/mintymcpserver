<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

/**
 * Core features that depend on the PrestaShop version the module runs on (8.0 to 9.x).
 *
 * Checked on the core itself (classes, properties) rather than on _PS_VERSION_, so that patched
 * or backported cores answer for what they really have.
 */
final class CoreFeatures
{
    /** @var array<string, bool> */
    private static array $cache = [];

    /**
     * Predefined feature values have a position (feature_value.position) from PrestaShop 9.0.
     */
    public static function featureValuePositions(): bool
    {
        return self::$cache[__FUNCTION__] ??= property_exists(\FeatureValue::class, 'position');
    }
}

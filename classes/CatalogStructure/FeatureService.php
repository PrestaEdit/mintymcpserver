<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\CoreFeatures;

/**
 * Writes features and their predefined values through Feature and FeatureValue,
 * as Catalog > Attributes & Features > Features does.
 */
class FeatureService extends StructureWriter
{
    private const FEATURE_ARGUMENTS = ['name' => 'name'];
    private const VALUE_ARGUMENTS = ['value' => 'value'];

    public function __construct(\Db $db, private readonly FeatureRepository $features)
    {
        parent::__construct($db);
    }

    /**
     * @param array<int, string> $names
     * @param list<int> $shops
     */
    public function createFeature(array $names, array $shops): int
    {
        $feature = new \Feature();
        self::setLang($feature, 'name', $names);
        $feature->id_shop_list = $shops;
        $this->save($feature, self::FEATURE_ARGUMENTS, 'feature');

        return (int) $feature->id;
    }

    /**
     * @param array<int, string> $names
     */
    public function updateFeature(int $idFeature, int $idShop, array $names): void
    {
        $feature = new \Feature($idFeature);
        self::setLang($feature, 'name', $names);
        $feature->id_shop_list = [$idShop];
        $this->save($feature, self::FEATURE_ARGUMENTS, 'feature');
    }

    public function moveFeature(int $idFeature, int $idShop, int $position): void
    {
        $this->writePosition('feature', 'id_feature', '', $this->features->featureOrder($idShop), $idFeature, $position);
        self::notifyUpdate(new \Feature($idFeature));
    }

    /**
     * Feature::delete() removes the feature, all its values and the product links, on every shop.
     *
     * @param list<int> $shops every shop of the feature
     */
    public function deleteFeature(int $idFeature, int $idShop, array $shops): void
    {
        $feature = new \Feature($idFeature);
        $feature->id_shop_list = $shops;
        if (!AllShopsContext::run($idShop, static fn (): bool => (bool) $feature->delete())) {
            throw new \RuntimeException(sprintf('The feature %d could not be deleted.', $idFeature));
        }
    }

    /**
     * @param array<int, string> $values
     */
    public function createValue(int $idFeature, array $values): int
    {
        $value = new \FeatureValue();
        $value->id_feature = $idFeature;
        $value->custom = false;
        self::setLang($value, 'value', $values);
        $this->save($value, self::VALUE_ARGUMENTS, 'feature value');

        return (int) $value->id;
    }

    /**
     * @param array<int, string> $values
     */
    public function updateValue(int $idValue, array $values): void
    {
        $value = new \FeatureValue($idValue);
        self::setLang($value, 'value', $values);
        $this->save($value, self::VALUE_ARGUMENTS, 'feature value');
    }

    public function moveValue(int $idValue, int $idFeature, int $position): void
    {
        if (!CoreFeatures::featureValuePositions()) {
            throw new InvalidArgumentsException('Feature values have no position before PrestaShop 9: they are listed in the order they were created.', 'Leave out position.', ['position' => 'not supported on this PrestaShop version']);
        }
        $this->writePosition('feature_value', 'id_feature_value', '', $this->features->valueOrder($idFeature), $idValue, $position);
        self::notifyUpdate(new \FeatureValue($idValue));
    }

    /**
     * FeatureValue::delete() also takes the value off every product that has it.
     */
    public function deleteValue(int $idValue): void
    {
        $value = new \FeatureValue($idValue);
        if (!$value->delete()) {
            throw new \RuntimeException(sprintf('The feature value %d could not be deleted.', $idValue));
        }
    }
}

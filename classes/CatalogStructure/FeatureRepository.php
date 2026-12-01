<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Support\CoreFeatures;

/**
 * Reads product features ("caractéristiques") and their values, on one shop.
 */
class FeatureRepository extends SqlReader
{
    /**
     * @return list<array{id_feature: int, name: string, position: int, values_count: int, products_count: int}>
     */
    public function features(int $idShop, int $idLang, ?string $query, int $limit, int $offset): array
    {
        $rows = $this->rows(
            'SELECT f.`id_feature`, fl.`name`, f.`position`,'
            . ' (SELECT COUNT(*) FROM ' . self::table('feature_value') . ' fv WHERE fv.`id_feature` = f.`id_feature` AND fv.`custom` = 0) AS values_count,'
            . ' (SELECT COUNT(DISTINCT fp.`id_product`) FROM ' . self::table('feature_product') . ' fp INNER JOIN ' . self::table('product_shop') . ' ps'
            . ' ON ps.`id_product` = fp.`id_product` AND ps.`id_shop` = ' . $idShop . ' WHERE fp.`id_feature` = f.`id_feature`) AS products_count'
            . $this->fromFeatures($idShop, $idLang, $query)
            . ' ORDER BY f.`position` ASC, f.`id_feature` ASC LIMIT ' . $offset . ', ' . $limit
        );

        return array_map(static fn (array $row): array => [
            'id_feature' => (int) $row['id_feature'],
            'name' => (string) $row['name'],
            'position' => (int) $row['position'] + 1,
            'values_count' => (int) $row['values_count'],
            'products_count' => (int) $row['products_count'],
        ], $rows);
    }

    public function featuresCount(int $idShop, int $idLang, ?string $query): int
    {
        return $this->count('SELECT COUNT(*)' . $this->fromFeatures($idShop, $idLang, $query));
    }

    /**
     * @return array{id_feature: int, position: int}|null
     */
    public function feature(int $idFeature): ?array
    {
        $row = $this->row('SELECT `id_feature`, `position` FROM ' . self::table('feature') . ' WHERE `id_feature` = ' . $idFeature);

        return null === $row ? null : ['id_feature' => (int) $row['id_feature'], 'position' => (int) $row['position']];
    }

    /**
     * @return array<string, array<string, string>> [iso => [name]]
     */
    public function featureTexts(int $idFeature): array
    {
        return $this->translations('feature_lang', 'id_feature', [$idFeature], ['name'])[$idFeature] ?? [];
    }

    /**
     * Feature id by name in a language (case-insensitive), null when there is none.
     */
    public function featureNamed(string $name, int $idLang): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT `id_feature` FROM ' . self::table('feature_lang') . ' WHERE `id_lang` = ' . $idLang
            . ' AND LOWER(TRIM(`name`)) = \'' . pSQL(mb_strtolower(trim($name))) . '\''
        );

        return $id > 0 ? $id : null;
    }

    /**
     * Values of a feature, in their order: the predefined ones, and the custom ones (one product each) on request.
     *
     * @return list<array{id_feature_value: int, value: string, custom: bool, position: int, products_count: int}>
     */
    public function values(int $idFeature, int $idShop, int $idLang, bool $withCustom, int $limit, int $offset): array
    {
        // PrestaShop 8 has no position on feature values: they come in the order of their ids.
        $positions = CoreFeatures::featureValuePositions();
        $rows = $this->rows(
            'SELECT fv.`id_feature_value`, fvl.`value`, fv.`custom`, ' . ($positions ? 'fv.`position`' : '0 AS `position`') . ','
            . ' (SELECT COUNT(DISTINCT fp.`id_product`) FROM ' . self::table('feature_product') . ' fp INNER JOIN ' . self::table('product_shop') . ' ps'
            . ' ON ps.`id_product` = fp.`id_product` AND ps.`id_shop` = ' . $idShop . ' WHERE fp.`id_feature_value` = fv.`id_feature_value`) AS products_count'
            . ' FROM ' . self::table('feature_value') . ' fv'
            . ' LEFT JOIN ' . self::table('feature_value_lang') . ' fvl ON fvl.`id_feature_value` = fv.`id_feature_value` AND fvl.`id_lang` = ' . $idLang
            . ' WHERE fv.`id_feature` = ' . $idFeature . ($withCustom ? '' : ' AND fv.`custom` = 0')
            . ' ORDER BY fv.`custom` ASC, ' . ($positions ? 'fv.`position` ASC, ' : '') . 'fv.`id_feature_value` ASC LIMIT ' . $offset . ', ' . $limit
        );

        return array_map(static fn (array $row, int $index): array => [
            'id_feature_value' => (int) $row['id_feature_value'],
            'value' => (string) $row['value'],
            'custom' => (bool) $row['custom'],
            'position' => $positions ? (int) $row['position'] + 1 : $offset + $index + 1,
            'products_count' => (int) $row['products_count'],
        ], $rows, array_keys($rows));
    }

    public function valuesCount(int $idFeature, bool $withCustom): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM ' . self::table('feature_value') . ' WHERE `id_feature` = ' . $idFeature . ($withCustom ? '' : ' AND `custom` = 0')
        );
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, array<string, string>>> [id => [iso => [value]]]
     */
    public function valueTexts(array $ids): array
    {
        return $this->translations('feature_value_lang', 'id_feature_value', $ids, ['value']);
    }

    /**
     * @return array{id_feature_value: int, id_feature: int, custom: bool, position: int}|null
     */
    public function value(int $idValue): ?array
    {
        $row = $this->row('SELECT `id_feature_value`, `id_feature`, `custom`, ' . (CoreFeatures::featureValuePositions() ? '`position`' : '0 AS `position`') . ' FROM ' . self::table('feature_value') . ' WHERE `id_feature_value` = ' . $idValue);

        return null === $row ? null : [
            'id_feature_value' => (int) $row['id_feature_value'],
            'id_feature' => (int) $row['id_feature'],
            'custom' => (bool) $row['custom'],
            'position' => (int) $row['position'],
        ];
    }

    /**
     * A predefined value of the feature with this text in this language, other than $exceptId.
     */
    public function valueNamed(int $idFeature, string $value, int $idLang, int $exceptId = 0): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT fv.`id_feature_value` FROM ' . self::table('feature_value') . ' fv INNER JOIN ' . self::table('feature_value_lang') . ' fvl'
            . ' ON fvl.`id_feature_value` = fv.`id_feature_value` AND fvl.`id_lang` = ' . $idLang
            . ' WHERE fv.`id_feature` = ' . $idFeature . ' AND fv.`custom` = 0 AND fv.`id_feature_value` <> ' . $exceptId
            . ' AND LOWER(TRIM(fvl.`value`)) = \'' . pSQL(mb_strtolower(trim($value))) . '\''
        );

        return $id > 0 ? $id : null;
    }

    /**
     * @return list<int>
     */
    public function valueIds(int $idFeature): array
    {
        return $this->ids('SELECT `id_feature_value` FROM ' . self::table('feature_value') . ' WHERE `id_feature` = ' . $idFeature, 'id_feature_value');
    }

    /**
     * Products holding the feature (or one of its values), on every shop: features are shared by all shops of a product.
     */
    public function productsCount(?int $idFeature, ?int $idValue): int
    {
        $where = null !== $idValue ? '`id_feature_value` = ' . $idValue : '`id_feature` = ' . (int) $idFeature;

        return $this->count('SELECT COUNT(DISTINCT `id_product`) FROM ' . self::table('feature_product') . ' WHERE ' . $where);
    }

    /**
     * Shops of the products holding the feature (or one of its values): deleting it takes it off
     * those products on every shop, whatever the shops of the feature.
     *
     * @return list<int>
     */
    public function productShops(?int $idFeature, ?int $idValue): array
    {
        $where = null !== $idValue ? 'fp.`id_feature_value` = ' . $idValue : 'fp.`id_feature` = ' . (int) $idFeature;

        return $this->ids(
            'SELECT DISTINCT ps.`id_shop` FROM ' . self::table('feature_product') . ' fp'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = fp.`id_product`'
            . ' WHERE ' . $where . ' ORDER BY ps.`id_shop`',
            'id_shop'
        );
    }

    /**
     * @return list<array{id_product: int, name: string}>
     */
    public function productsSample(?int $idFeature, ?int $idValue, int $idShop, int $idLang, int $limit): array
    {
        $where = null !== $idValue ? 'fp.`id_feature_value` = ' . $idValue : 'fp.`id_feature` = ' . (int) $idFeature;
        $rows = $this->rows(
            'SELECT DISTINCT fp.`id_product`, pl.`name` FROM ' . self::table('feature_product') . ' fp'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = fp.`id_product` AND ps.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('product_lang') . ' pl ON pl.`id_product` = fp.`id_product` AND pl.`id_lang` = ' . $idLang . ' AND pl.`id_shop` = ' . $idShop
            . ' WHERE ' . $where . ' ORDER BY fp.`id_product` LIMIT ' . $limit
        );

        return array_map(static fn (array $row): array => ['id_product' => (int) $row['id_product'], 'name' => (string) $row['name']], $rows);
    }

    /**
     * @return array{all: list<int>, on_shop: list<int>}
     */
    public function featureOrder(int $idShop): array
    {
        return [
            'all' => $this->ids('SELECT `id_feature` FROM ' . self::table('feature') . ' ORDER BY `position`, `id_feature`', 'id_feature'),
            'on_shop' => $this->ids(
                'SELECT f.`id_feature` FROM ' . self::table('feature') . ' f INNER JOIN ' . self::table('feature_shop') . ' s'
                . ' ON s.`id_feature` = f.`id_feature` AND s.`id_shop` = ' . $idShop . ' ORDER BY f.`position`, f.`id_feature`',
                'id_feature'
            ),
        ];
    }

    /**
     * Predefined values of the feature in their order (values follow the shops of their feature).
     *
     * @return array{all: list<int>, on_shop: list<int>}
     */
    public function valueOrder(int $idFeature): array
    {
        $ids = $this->ids(
            'SELECT `id_feature_value` FROM ' . self::table('feature_value') . ' WHERE `id_feature` = ' . $idFeature . ' AND `custom` = 0 ORDER BY ' . (CoreFeatures::featureValuePositions() ? '`position`, ' : '') . '`id_feature_value`',
            'id_feature_value'
        );

        return ['all' => $ids, 'on_shop' => $ids];
    }

    /**
     * @param list<int> $valueIds
     *
     * @return list<int>
     */
    public function priceRulesOn(array $valueIds): array
    {
        return $this->priceRulesWithCondition('feature', $valueIds);
    }

    private function fromFeatures(int $idShop, int $idLang, ?string $query): string
    {
        return ' FROM ' . self::table('feature') . ' f'
            . ' INNER JOIN ' . self::table('feature_shop') . ' fs ON fs.`id_feature` = f.`id_feature` AND fs.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('feature_lang') . ' fl ON fl.`id_feature` = f.`id_feature` AND fl.`id_lang` = ' . $idLang
            . (null === $query || '' === trim($query) ? '' : ' WHERE fl.`name` LIKE ' . self::contains($query));
    }
}

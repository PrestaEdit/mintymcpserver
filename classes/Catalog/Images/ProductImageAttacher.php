<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use Db;
use Hook;
use Image;
use ImageType;
use PrestaShopLogger;
use Product;

/**
 * Puts a prepared photo on a product, as the back office would: on every shop of the
 * product, at the end of its images, thumbnails in every format the shop serves.
 *
 * The fingerprints of the product's images are kept in FINGERPRINT_TABLE, so telling a
 * duplicate costs one query once each image has been read.
 */
class ProductImageAttacher
{
    public const FINGERPRINT_TABLE = 'mintymcpserver_image_fingerprint';

    public function __construct(
        private readonly ImagePreparer $preparer = new ImagePreparer(),
    ) {
    }

    /**
     * Images of a product on a shop, in their order. The fingerprints, which may read
     * every original once, only when $withFingerprints.
     *
     * @return list<array{id: int, position: int, cover: bool, legend: string, fingerprint: ImageFingerprint|null}>
     */
    public function images(int $idProduct, int $idShop, int $idLang, bool $withFingerprints = true): array
    {
        $rows = Db::getInstance()->executeS(sprintf(
            'SELECT i.`id_image`, i.`position`, ims.`cover`, il.`legend`, f.`fingerprint`, f.`file_mtime`
             FROM `%1$simage` i
             INNER JOIN `%1$simage_shop` ims ON ims.`id_image` = i.`id_image` AND ims.`id_shop` = %3$d
             LEFT JOIN `%1$simage_lang` il ON il.`id_image` = i.`id_image` AND il.`id_lang` = %4$d
             LEFT JOIN `%1$s%2$s` f ON f.`id_image` = i.`id_image`
             WHERE i.`id_product` = %5$d
             ORDER BY i.`position`',
            _DB_PREFIX_,
            self::FINGERPRINT_TABLE,
            $idShop,
            $idLang,
            $idProduct
        )) ?: [];

        $images = [];
        foreach ($rows as $row) {
            $idImage = (int) $row['id_image'];
            $images[] = [
                'id' => $idImage,
                'position' => (int) $row['position'],
                'cover' => (bool) $row['cover'],
                'legend' => (string) $row['legend'],
                'fingerprint' => $withFingerprints ? $this->fingerprint($idImage, $row['fingerprint'], (int) $row['file_mtime']) : null,
            ];
        }

        return $images;
    }

    /**
     * The image of the product that is this photo, if any.
     *
     * @param list<array{id: int, fingerprint: ImageFingerprint|null}> $images from images()
     */
    public function findSame(ImageFingerprint $photo, array $images): ?int
    {
        foreach ($images as $image) {
            if (null !== $image['fingerprint'] && $photo->isSameImageAs($image['fingerprint'])) {
                return $image['id'];
            }
        }

        return null;
    }

    /**
     * Every image of the product, all shops, in their order. The order is shared by
     * the shops: each shows its own images in it.
     *
     * @return list<int>
     */
    public function order(int $idProduct): array
    {
        return array_map('intval', array_column(Db::getInstance()->executeS(
            'SELECT `id_image` FROM `' . _DB_PREFIX_ . 'image` WHERE `id_product` = ' . $idProduct . ' ORDER BY `position`, `id_image`'
        ) ?: [], 'id_image'));
    }

    /**
     * @return list<int>
     */
    public function shopsOfImage(int $idImage): array
    {
        return array_map('intval', array_column(Db::getInstance()->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'image_shop` WHERE `id_image` = ' . $idImage
        ) ?: [], 'id_shop'));
    }

    /**
     * Shops of the product: a photo attached to it goes on each of them.
     *
     * @return list<int>
     */
    public function shopsOfProduct(int $idProduct): array
    {
        return array_values(array_map('intval', array_column(Product::getShopsByProduct($idProduct) ?: [], 'id_shop')));
    }

    /**
     * New order of the product's images (every one of them, see order()), and
     * optionally a new cover.
     *
     * @param list<int> $order
     */
    public function arrange(int $idProduct, array $order, ?int $coverImageId): void
    {
        $db = Db::getInstance();
        foreach (array_values($order) as $index => $idImage) {
            $db->update('image', ['position' => $index + 1], '`id_image` = ' . (int) $idImage . ' AND `id_product` = ' . $idProduct);
        }
        if (null !== $coverImageId) {
            $this->makeCover($idProduct, $coverImageId);
        }
        $this->forgetCachedThumbnails($idProduct, array_map('intval', array_column(Product::getShopsByProduct($idProduct) ?: [], 'id_shop')));
    }

    /**
     * Takes an image of the product off these shops. Off its last shop, the image is
     * deleted with its files, and its combinations no longer show it. Every shop left
     * without a cover gets its first image as cover.
     *
     * @param list<int> $shopIds shops of the image to take it off
     *
     * @throws \RuntimeException when the image cannot be removed
     */
    public function remove(int $idProduct, int $idImage, array $shopIds): void
    {
        if (!$this->exists($idProduct, $idImage)) {
            throw new \RuntimeException(sprintf('Image %d is not a photo of product %d.', $idImage, $idProduct));
        }
        // Not new Image($id): it loads nothing when the shop of the context no longer shows the image.
        $image = new Image();
        $image->id = $idImage;
        $image->id_product = $idProduct;
        // ObjectModel::delete() takes the image off these shops only, and deletes it
        // (row, files, combination links) once no shop shows it.
        $image->id_shop_list = $shopIds;
        if (!$image->delete()) {
            // Image::delete() also answers false when the rows are gone but the original
            // file was already missing: the image is deleted all the same.
            if ($this->exists($idProduct, $idImage)) {
                throw new \RuntimeException(sprintf('Image %d of product %d could not be removed.', $idImage, $idProduct));
            }
            $this->afterLostOriginal($idProduct, $idImage);
        }
        if ([] === $this->shopsOfImage($idImage)) {
            Db::getInstance()->delete(self::FINGERPRINT_TABLE, '`id_image` = ' . $idImage);
        }

        $this->repairCovers($idProduct);
        $this->forgetCachedThumbnails($idProduct, $this->shopsOfProduct($idProduct));
    }

    /**
     * Whether the image row exists, for this product. Read again on every call.
     *
     * @phpstan-impure
     */
    public function exists(int $idProduct, int $idImage): bool
    {
        return (int) Db::getInstance()->getValue('SELECT `id_product` FROM `' . _DB_PREFIX_ . 'image` WHERE `id_image` = ' . $idImage) === $idProduct;
    }

    /**
     * Combinations of a product on a shop, with the images each one shows.
     *
     * @return list<array{id: int, reference: string, ean13: string, name: string, imageIds: list<int>}>
     */
    public function combinations(int $idProduct, int $idShop, int $idLang): array
    {
        $db = Db::getInstance();
        $rows = $db->executeS(sprintf(
            'SELECT pa.`id_product_attribute`, pa.`reference`, pa.`ean13`,
                GROUP_CONCAT(CONCAT(agl.`name`, ": ", al.`name`) ORDER BY ag.`position`, a.`position` SEPARATOR ", ") AS `name`
             FROM `%1$sproduct_attribute` pa
             INNER JOIN `%1$sproduct_attribute_shop` pas ON pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = %3$d
             LEFT JOIN `%1$sproduct_attribute_combination` pac ON pac.`id_product_attribute` = pa.`id_product_attribute`
             LEFT JOIN `%1$sattribute` a ON a.`id_attribute` = pac.`id_attribute`
             LEFT JOIN `%1$sattribute_group` ag ON ag.`id_attribute_group` = a.`id_attribute_group`
             LEFT JOIN `%1$sattribute_lang` al ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = %4$d
             LEFT JOIN `%1$sattribute_group_lang` agl ON agl.`id_attribute_group` = ag.`id_attribute_group` AND agl.`id_lang` = %4$d
             WHERE pa.`id_product` = %2$d
             GROUP BY pa.`id_product_attribute`, pa.`reference`, pa.`ean13`
             ORDER BY pa.`id_product_attribute`',
            _DB_PREFIX_,
            $idProduct,
            $idShop,
            $idLang
        )) ?: [];
        if ([] === $rows) {
            return [];
        }

        $images = [];
        foreach ($db->executeS(sprintf(
            'SELECT `id_product_attribute`, `id_image` FROM `%sproduct_attribute_image` WHERE `id_product_attribute` IN (%s) ORDER BY `id_image`',
            _DB_PREFIX_,
            implode(',', array_map(static fn (array $row): int => (int) $row['id_product_attribute'], $rows))
        )) ?: [] as $link) {
            $images[(int) $link['id_product_attribute']][] = (int) $link['id_image'];
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_product_attribute'],
            'reference' => (string) $row['reference'],
            'ean13' => (string) $row['ean13'],
            'name' => (string) $row['name'],
            'imageIds' => $images[(int) $row['id_product_attribute']] ?? [],
        ], $rows);
    }

    /**
     * Shows an image of the product on these combinations too, next to the images
     * they already show. On the shop, a combination with images linked shows only those.
     *
     * @param list<int> $combinationIds combinations of the image's product
     */
    public function linkToCombinations(int $idImage, array $combinationIds): void
    {
        foreach ($combinationIds as $idCombination) {
            if (!Db::getInstance()->insert('product_attribute_image', [
                'id_product_attribute' => (int) $idCombination,
                'id_image' => $idImage,
            ], false, true, Db::INSERT_IGNORE)) {
                throw new \RuntimeException(sprintf('Image %d could not be linked to combination %d.', $idImage, $idCombination));
            }
        }
    }

    /**
     * Puts the photo on every shop of the product, as a new image at the end.
     *
     * $started receives the image id as soon as its rows exist, before the slow part: the
     * caller journals it, so that a request killed by the time limit leaves an image the
     * next call completes with finish(), not a half-made one.
     *
     * @param array<int, string> $legends alternative text by language id
     * @param list<int> $combinationIds combinations of the product the photo shows
     * @param (callable(int): void)|null $started
     *
     * @return int the new image id
     *
     * @throws \RuntimeException when the image cannot be created; nothing is left behind
     */
    public function attach(string $file, ImageFingerprint $fingerprint, int $idProduct, bool $cover, array $legends, array $combinationIds = [], ?callable $started = null): int
    {
        $shopIds = $this->shopsOfProduct($idProduct);
        if ([] === $shopIds) {
            throw new \RuntimeException(sprintf('Product %d is on no shop.', $idProduct));
        }

        $image = new Image();
        $image->id_product = $idProduct;
        $image->cover = false;
        foreach ($legends as $idLang => $legend) {
            $image->legend[$idLang] = $legend;
        }
        $image->id_shop_list = $shopIds;
        if (!$image->add()) {
            throw new \RuntimeException(sprintf('The image of product %d could not be created.', $idProduct));
        }
        if (null !== $started) {
            $started((int) $image->id);
        }
        $this->finish($file, $fingerprint, $idProduct, (int) $image->id, $cover, $combinationIds);

        return (int) $image->id;
    }

    /**
     * Builds the rest of an image whose rows exist: again from the start of this list when
     * an earlier request died on the way, every step can run twice.
     *  1. the original, copied again (a killed copy may be truncated);
     *  2. the combination links (INSERT IGNORE);
     *  3. the thumbnails, the slow part;
     *  4. the cover, only now: a cover without thumbnails would break the product on the
     *     front, while a gallery photo without them only misses at the end of the list;
     *  5. the watermark hook, the cached back-office thumbnails, and the fingerprint.
     * The caller records the attachment as finished afterwards.
     *
     * @param list<int> $combinationIds
     *
     * @throws \RuntimeException when it cannot be built; the image is then deleted
     */
    public function finish(string $file, ImageFingerprint $fingerprint, int $idProduct, int $idImage, bool $cover, array $combinationIds = []): void
    {
        $image = new Image();
        $image->id = $idImage;
        $image->id_product = $idProduct;
        try {
            $path = $image->getPathForCreation();
            if (false === $path || !copy($file, $path . '.jpg')) {
                throw new \RuntimeException('The photo could not be copied into the product images.');
            }
            chmod($path . '.jpg', 0644);
            $this->linkToCombinations($idImage, $combinationIds);
            $types = array_map(static fn (array $type): ImageType => new ImageType((int) $type['id_image_type']), ImageType::getImagesTypes('products') ?: []);
            (new ThumbnailGenerator())->generate($path . '.jpg', array_values($types), $idImage);
        } catch (\Throwable $e) {
            // Image::delete() also removes the files already written.
            $image->id_shop_list = $this->shopsOfImage($idImage);
            $image->delete();
            throw new \RuntimeException(sprintf('Product %d: %s', $idProduct, $e->getMessage()), 0, $e);
        }

        $shopIds = $this->shopsOfImage($idImage);
        $this->setCover($idProduct, $idImage, $shopIds, $cover);
        Hook::exec('actionWatermark', ['id_image' => $idImage, 'id_product' => $idProduct]);
        $this->forgetCachedThumbnails($idProduct, $shopIds);
        $this->storeFingerprint($idImage, $fingerprint, (int) filemtime($path . '.jpg'));
    }

    /**
     * Every image of the product, whatever shop shows it, with its fingerprint: a photo
     * attached goes on every shop of the product, so a duplicate is looked for on all of them.
     *
     * @param list<int> $excluded images left out (unfinished ones)
     *
     * @return list<array{id: int, fingerprint: ImageFingerprint|null}>
     */
    public function imagesOfAllShops(int $idProduct, array $excluded = []): array
    {
        $rows = Db::getInstance()->executeS(sprintf(
            'SELECT i.`id_image`, f.`fingerprint`, f.`file_mtime`
             FROM `%1$simage` i
             LEFT JOIN `%1$s%2$s` f ON f.`id_image` = i.`id_image`
             WHERE i.`id_product` = %3$d
             ORDER BY i.`position`',
            _DB_PREFIX_,
            self::FINGERPRINT_TABLE,
            $idProduct
        )) ?: [];

        $images = [];
        foreach ($rows as $row) {
            $idImage = (int) $row['id_image'];
            if (!in_array($idImage, $excluded, true)) {
                $images[] = ['id' => $idImage, 'fingerprint' => $this->fingerprint($idImage, $row['fingerprint'], (int) $row['file_mtime'])];
            }
        }

        return $images;
    }

    /**
     * An image the product already shows, for a photo dropped again: it goes on the shops
     * of the product that do not show it yet, on these combinations, and becomes the cover
     * when asked.
     *
     * @param list<int> $shopIds shops of the product that do not show it
     * @param list<int> $combinationIds
     */
    public function extend(int $idProduct, int $idImage, array $shopIds, array $combinationIds, bool $cover): void
    {
        if ([] !== $shopIds) {
            $image = new Image();
            $image->id = $idImage;
            $image->id_product = $idProduct;
            if (true !== $image->associateTo($shopIds, $idProduct)) {
                throw new \RuntimeException(sprintf('Image %d could not be added to shops %s.', $idImage, implode(', ', $shopIds)));
            }
        }
        $this->linkToCombinations($idImage, $combinationIds);
        $this->setCover($idProduct, $idImage, $this->shopsOfImage($idImage), $cover);
        $this->forgetCachedThumbnails($idProduct, $this->shopsOfProduct($idProduct));
    }

    /**
     * The fingerprint of an image, read from its file once, then kept until the file changes.
     */
    private function fingerprint(int $idImage, ?string $stored, int $storedMtime): ?ImageFingerprint
    {
        $file = _PS_PRODUCT_IMG_DIR_ . Image::getImgFolderStatic($idImage) . $idImage . '.jpg';
        if (!is_file($file)) {
            return null;
        }
        $mtime = (int) filemtime($file);
        if (null !== $stored && $mtime === $storedMtime) {
            return ImageFingerprint::fromString($stored);
        }

        try {
            $fingerprint = $this->preparer->fingerprint($file);
        } catch (\InvalidArgumentException $e) {
            // An unreadable image cannot be compared: it does not block the import.
            // Logged once per image, not on every call that reads it.
            PrestaShopLogger::addLog(sprintf('mintymcpserver: image %d cannot be fingerprinted: %s', $idImage, $e->getMessage()), 2, null, 'Image', $idImage, false);

            return null;
        }
        $this->storeFingerprint($idImage, $fingerprint, $mtime);

        return $fingerprint;
    }

    private function storeFingerprint(int $idImage, ImageFingerprint $fingerprint, int $mtime): void
    {
        Db::getInstance()->insert(self::FINGERPRINT_TABLE, [
            'id_image' => $idImage,
            'fingerprint' => pSQL($fingerprint->toString()),
            'file_mtime' => $mtime,
        ], false, true, Db::REPLACE);
    }

    /**
     * The new image becomes the cover when asked, or on every shop where the product
     * has none. The core keeps a cover per shop (image_shop) and a global one (image).
     *
     * @param list<int> $shopIds
     */
    private function setCover(int $idProduct, int $idImage, array $shopIds, bool $cover): void
    {
        $db = Db::getInstance();
        if ($cover) {
            $this->makeCover($idProduct, $idImage);

            return;
        }

        // Not Image::getCover(): PrestaShop 9.0 gives it no shop parameter.
        $covered = array_map('intval', array_column($db->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'image_shop` WHERE `id_product` = ' . $idProduct . ' AND `cover` = 1'
        ) ?: [], 'id_shop'));
        foreach (array_diff($shopIds, $covered) as $idShop) {
            $db->update('image_shop', ['cover' => 1], '`id_image` = ' . $idImage . ' AND `id_shop` = ' . (int) $idShop);
        }
        if (!Image::getGlobalCover($idProduct)) {
            $db->update('image', ['cover' => 1], '`id_image` = ' . $idImage);
        }
    }

    /**
     * The image becomes the cover on every shop that shows it. It takes the global cover
     * too, unless that one belongs to other shops only (a product can show other photos
     * on each shop).
     */
    private function makeCover(int $idProduct, int $idImage): void
    {
        $db = Db::getInstance();
        $shopIds = $this->shopsOfImage($idImage);
        $global = Image::getGlobalCover($idProduct);
        $globalCover = is_array($global) ? (int) $global['id_image'] : 0;
        if ([] !== $shopIds) {
            // Cleared first: (id_product, id_shop, cover) is unique.
            $db->update('image_shop', ['cover' => null], '`id_product` = ' . $idProduct . ' AND `id_shop` IN (' . implode(',', $shopIds) . ')', 0, true);
        }
        $db->update('image_shop', ['cover' => 1], '`id_image` = ' . $idImage);
        if (0 === $globalCover || [] !== array_intersect($shopIds, $this->shopsOfImage($globalCover)) || [] === $this->shopsOfImage($globalCover)) {
            $db->update('image', ['cover' => null], '`id_product` = ' . $idProduct, 0, true);
            $db->update('image', ['cover' => 1], '`id_image` = ' . $idImage);
        }
    }

    /**
     * Image::delete() stops before renumbering the positions and deleting the thumbnails
     * when the original file is missing: both are done here.
     */
    private function afterLostOriginal(int $idProduct, int $idImage): void
    {
        $folder = _PS_PRODUCT_IMG_DIR_ . Image::getImgFolderStatic($idImage);
        foreach (glob($folder . $idImage . '-*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $db = Db::getInstance();
        $db->execute('SET @position:=0', false);
        $db->execute('UPDATE `' . _DB_PREFIX_ . 'image` SET `position` = (@position:=@position+1) WHERE `id_product` = ' . $idProduct . ' ORDER BY `position` ASC');
    }

    /**
     * A shop that shows images of the product but no cover takes its first one, and so
     * does the global cover when it is gone.
     */
    private function repairCovers(int $idProduct): void
    {
        $db = Db::getInstance();
        $rows = $db->executeS(
            'SELECT ims.`id_shop`, ims.`id_image`, ims.`cover` FROM `' . _DB_PREFIX_ . 'image_shop` ims
             INNER JOIN `' . _DB_PREFIX_ . 'image` i ON i.`id_image` = ims.`id_image`
             WHERE i.`id_product` = ' . $idProduct . ' ORDER BY i.`position`, i.`id_image`'
        ) ?: [];
        $first = [];
        $covered = [];
        foreach ($rows as $row) {
            $first[(int) $row['id_shop']] ??= (int) $row['id_image'];
            if ((int) $row['cover']) {
                $covered[(int) $row['id_shop']] = true;
            }
        }
        foreach ($first as $idShop => $idImage) {
            if (!isset($covered[$idShop])) {
                $db->update('image_shop', ['cover' => 1], '`id_image` = ' . $idImage . ' AND `id_shop` = ' . $idShop);
            }
        }
        $order = $this->order($idProduct);
        if ([] !== $order && !Image::getGlobalCover($idProduct)) {
            $db->update('image', ['cover' => 1], '`id_image` = ' . $order[0]);
        }
    }

    /**
     * The back office lists show cached copies of the cover (img/tmp), never refreshed.
     *
     * @param list<int> $shopIds
     */
    private function forgetCachedThumbnails(int $idProduct, array $shopIds): void
    {
        $files = [_PS_TMP_IMG_DIR_ . 'product_' . $idProduct . '.jpg'];
        foreach ($shopIds as $idShop) {
            $files[] = _PS_TMP_IMG_DIR_ . 'product_mini_' . $idProduct . '_' . $idShop . '.jpg';
        }
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}

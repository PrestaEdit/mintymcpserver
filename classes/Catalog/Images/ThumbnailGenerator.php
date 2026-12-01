<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use ImageManager;
use ImageType;
use PrestaShop\PrestaShop\Adapter\Configuration as ConfigurationAdapter;
use PrestaShop\PrestaShop\Adapter\Image\ImageGenerator;
use PrestaShop\PrestaShop\Core\Image\ImageFormatConfiguration;

/**
 * Writes the thumbnails of a product photo, for every image type, as the back office does.
 *
 * The core ImageGenerator changed between versions: no constructor on PrestaShop 8.0, a feature
 * flag repository (Symfony only) on 8.1 and 8.2, only the image formats on 9.x. PrestaShop 9 runs it;
 * the earlier versions run the same resize loop here, so it also works from the MCP endpoint (a front
 * controller, where the back-office services are not available).
 */
final class ThumbnailGenerator
{
    /**
     * @param list<ImageType> $types
     */
    public function generate(string $sourcePath, array $types, int $idImage): void
    {
        if (self::coreGeneratorTakesFormatsOnly()) {
            /* @phpstan-ignore-next-line arguments.count, argument.type (PrestaShop 9 constructor) */
            (new ImageGenerator(new ImageFormatConfiguration(new ConfigurationAdapter())))->generateImagesByTypes($sourcePath, $types, $idImage);

            return;
        }

        $formats = class_exists(ImageFormatConfiguration::class)
            ? (new ImageFormatConfiguration(new ConfigurationAdapter()))->getGenerationFormats()
            : ['jpg'];
        $highDpi = (bool) \Configuration::get('PS_HIGHT_DPI');
        $base = dirname($sourcePath) . DIRECTORY_SEPARATOR . $idImage;
        foreach ($types as $type) {
            foreach ($formats as $format) {
                // jpg: ImageManager picks jpg or png from the source; webp and avif are forced.
                $force = 'jpg' !== $format;
                $sizes = $highDpi ? ['' => 1, '2x' => 2] : ['' => 1];
                foreach ($sizes as $suffix => $factor) {
                    $target = sprintf('%s-%s%s.%s', $base, stripslashes($type->name), $suffix, $format);
                    if (!ImageManager::resize($sourcePath, $target, (int) $type->width * $factor, (int) $type->height * $factor, $format, $force)) {
                        throw new \RuntimeException(sprintf('The thumbnail "%s" could not be written.', $type->name));
                    }
                }
            }
        }
    }

    private static function coreGeneratorTakesFormatsOnly(): bool
    {
        $constructor = (new \ReflectionClass(ImageGenerator::class))->getConstructor();

        return null !== $constructor
            && 1 === $constructor->getNumberOfParameters()
            && ImageFormatConfiguration::class === (string) $constructor->getParameters()[0]->getType();
    }
}

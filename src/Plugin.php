<?php

namespace Noo\CraftBlurhash;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\elements\Asset;
use craft\events\ModelEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\services\Utilities;
use Noo\CraftBlurhash\models\Settings;
use Noo\CraftBlurhash\services\BlurhashService;
use Noo\CraftBlurhash\twig\BlurhashExtension;
use Noo\CraftBlurhash\utilities\BlurhashUtility;
use yii\base\Event;

/**
 * @property-read BlurhashService $blurhash
 * @property-read Settings $settings
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.2.0';

    public const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'image/avif',
        'image/bmp',
        'image/tiff',
    ];

    public function init(): void
    {
        parent::init();

        $this->setComponents([
            'blurhash' => BlurhashService::class,
        ]);

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'Noo\\CraftBlurhash\\console\\controllers';
        }

        Craft::$app->view->registerTwigExtension(new BlurhashExtension());

        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = BlurhashUtility::class;
            }
        );

        Event::on(
            Asset::class,
            Asset::EVENT_AFTER_SAVE,
            function (ModelEvent $event) {
                /** @var Asset $asset */
                $asset = $event->sender;

                if ($asset->propagating) {
                    return;
                }

                $force = $asset->getScenario() === Asset::SCENARIO_REPLACE;
                if (!$this->isProcessable($asset)) {
                    if ($force || $asset->kind === Asset::KIND_IMAGE) {
                        $this->blurhash->clearForAsset($asset);
                    }
                    return;
                }
                if (!$force && ! $this->blurhash->needsCompute($asset)) {
                    return;
                }

                $this->blurhash->queueCompute($asset, $force);
            }
        );
    }

    public function isProcessable(Asset $asset): bool
    {
        return $this->isProcessableImage($asset)
            || $this->isProcessableBunnyStreamVideo($asset);
    }

    public function isProcessableImage(Asset $asset): bool
    {
        return $asset->getVolumeId() !== null
            && in_array($asset->mimeType, self::ALLOWED_MIME_TYPES, true);
    }

    public function isProcessableBunnyStreamVideo(Asset $asset): bool
    {
        return $asset->getVolumeId() !== null
            && $asset->kind === Asset::KIND_VIDEO
            && $asset->hasMethod('isBunnyStreamVideoReady')
            && $asset->isBunnyStreamVideoReady();
    }

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }
}

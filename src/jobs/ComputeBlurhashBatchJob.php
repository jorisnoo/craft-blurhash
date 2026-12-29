<?php

namespace Noo\CraftBlurhash\jobs;

use craft\elements\Asset;
use craft\queue\BaseJob;
use Noo\CraftBlurhash\Plugin;

class ComputeBlurhashBatchJob extends BaseJob
{
    /** @var int[] */
    public array $assetIds = [];
    public ?int $siteId = null;
    public bool $force = false;

    public function execute($queue): void
    {
        $total = count($this->assetIds);

        // Forced work cannot skip finished images on retry. Give each image
        // its own timeout, including when retrying a previously queued batch.
        if ($this->force && $total > 1) {
            foreach ($this->assetIds as $assetId) {
                if (!$queue->push(new self([
                    'assetIds' => [$assetId],
                    'siteId' => $this->siteId,
                    'force' => true,
                ]))) {
                    throw new \RuntimeException('Queue refused the blurhash refresh.');
                }
            }
            return;
        }

        foreach ($this->assetIds as $i => $assetId) {
            $this->setProgress($queue, $i / $total);

            $asset = Asset::find()->id($assetId)->siteId($this->siteId)->one();

            if (! $asset || !Plugin::getInstance()->isProcessable($asset)) {
                continue;
            }

            Plugin::getInstance()->blurhash->computeAndStore($asset, $this->force);
        }
    }

    protected function defaultDescription(): ?string
    {
        $count = count($this->assetIds);

        return $count === 1
            ? "Computing blurhash for asset #{$this->assetIds[0]}"
            : "Computing blurhash for {$count} assets";
    }
}

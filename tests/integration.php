<?php

use craft\db\Query;
use craft\elements\Asset;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\fs\Local;
use craft\helpers\Db;
use craft\models\Volume;
use Noo\CraftBlurhash\console\controllers\GenerateController;
use Noo\CraftBlurhash\controllers\BlurhashController;
use Noo\CraftBlurhash\jobs\ComputeBlurhashBatchJob;
use Noo\CraftBlurhash\jobs\ComputeBlurhashJob;
use Noo\CraftBlurhash\migrations\Install;
use Noo\CraftBlurhash\migrations\m260515_000000_add_source_date_modified;
use Noo\CraftBlurhash\migrations\m261119_000000_normalize_source_time;
use Noo\CraftBlurhash\models\BlurhashRecord;
use Noo\CraftBlurhash\Plugin;
use Noo\CraftBlurhash\services\BlurhashService;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

$base = getenv('CRAFT_BASE_PATH');
if (!preg_match('~^/tmp/craft-blurhash\.[a-zA-Z0-9]+$~D', (string)$base)
    || getenv('CRAFT_DB_DSN') !== "mysql:unix_socket=$base/db.sock;dbname=blurhash_test") {
    throw new RuntimeException('Use bash scripts/test-integration.sh (isolated database required).');
}
require dirname(__DIR__).'/vendor/autoload.php';
$mode = $argv[1];
if ($mode === 'utility') {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = "$base/web/index.php";
    $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['REQUEST_URI'] = '/admin/utilities/blurhash';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}
$type = $mode === 'utility' ? 'web' : 'console';
$app = require dirname(__DIR__)."/vendor/craftcms/cms/bootstrap/$type.php";
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, "$error\n");
    exit(1);
});
if ($mode === 'install/craft') {
    exit($app->run());
}
$plugin = new Plugin('blurhash', $app);
$service = $plugin->blurhash;
$queue = $app->getQueue();

function check(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function imageFile(int $color): string
{
    $file = tempnam(getenv('CRAFT_BASE_PATH'), 'source');
    $gd = imagecreatetruecolor(12, 10);
    imagefill($gd, 0, 0, $color);
    imagepng($gd, $file);
    return $file;
}

function drain(): void
{
    $q = Craft::$app->getQueue();
    $q->run();
    check($q->getTotalJobs() === 0, json_encode($q->getJobInfo(), JSON_THROW_ON_ERROR));
}

if ($mode === 'generate') {
    exit((new GenerateController('generate', $plugin))->actionIndex());
}

if ($mode === 'compute') {
    $service->computeAndStore($app->getAssets()->getAssetById((int)$argv[2]));
    exit(0);
}

if ($mode === 'utility') {
    $controller = new BlurhashController('blurhash', $plugin);
    try {
        $controller->actionRegenerateAll();
        throw new RuntimeException('Regeneration accepted GET.');
    } catch (MethodNotAllowedHttpException) {
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    try {
        $controller->actionGenerateMissing();
        throw new RuntimeException('Generation accepted an anonymous user.');
    } catch (ForbiddenHttpException) {
    }
    $app->getUser()->setIdentity(User::find()->username('testadmin')->one());
    $before = BlurhashRecord::find()->one();
    $controller->actionRegenerateAll();
    check(BlurhashRecord::findOne($before->id)->blurhash === $before->blurhash, 'The CP wiped a live placeholder.');
    check($queue->getTotalJobs() === 1, 'The CP must enqueue only the dispatcher.');
    // Change the stored value without changing its mtime to prove force reaches the worker.
    BlurhashRecord::updateAll(['blurhash' => '000000'], ['id' => $before->id]);
    $queue->executeJob();
    $jobs = $queue->getJobInfo();
    check(count($jobs) === 1, 'Dispatcher did not schedule one batch: '.json_encode($jobs));
    $batch = $queue->getJobDetails($jobs[0]['id'])['job'];
    check($batch->force && (int)$batch->assetIds[0] === (int)$before->assetId, 'Force and asset ID did not reach the batch.');
    drain();
    check(BlurhashRecord::findOne($before->id)->blurhash === $before->blurhash, 'Regenerate All skipped the current asset.');
    BlurhashRecord::updateAll(['blurhash' => '000000'], ['id' => $before->id]);

    // Retry an old 50-image batch with deleted assets ahead of the live one.
    $ids = [...range(10001, 10049), (int)$before->assetId];
    $queue->push(new ComputeBlurhashBatchJob(['assetIds' => $ids, 'siteId' => $batch->siteId, 'force' => true]));
    $queue->executeJob();
    $scheduled = [];
    foreach ($queue->getJobInfo() as $info) {
        $job = $queue->getJobDetails($info['id'])['job'];
        check($job->force && $job->siteId === $batch->siteId && count($job->assetIds) === 1, 'Forced refresh shared a worker timeout.');
        $scheduled[] = $job->assetIds[0];
    }
    sort($scheduled);
    sort($ids);
    check($scheduled === $ids, 'Forced refresh lost or duplicated an asset.');
    drain();
    $refreshed = BlurhashRecord::findOne($before->id);
    check($refreshed->blurhash === $before->blurhash, "Forced refresh: expected $before->blurhash; got $refreshed->blurhash");
    $controller->actionGenerateMissing();
    $queue->executeJob();
    check($queue->getTotalJobs() === 0, 'Generate Missing included a generated asset.');
    BlurhashRecord::deleteAll(['id' => $before->id]);
    $controller->actionGenerateMissing();
    drain();
    check(BlurhashRecord::find()->one()?->blurhash === $before->blurhash, 'Generate Missing did not compute the missing asset.');
    BlurhashRecord::deleteAll(['assetId' => $before->assetId]); // leave this asset for the console test
    echo "Utility action, permission and batch checks passed.\n";
    exit(0);
}

check($mode === 'assets', 'Unknown test mode.');
(new Install())->safeUp();
$fs = new Local(['name' => 'Images', 'handle' => 'images', 'path' => "$base/images"]);
check($app->getFs()->saveFilesystem($fs), json_encode($fs->getErrors()));
$volume = new Volume(['name' => 'Images', 'handle' => 'images', 'fsHandle' => 'images']);
check($app->getVolumes()->saveVolume($volume), json_encode($volume->getErrors()));
$asset = new Asset([
    'newFolderId' => $app->getAssets()->getRootFolderByVolumeId($volume->id)->id,
    'newFilename' => 'image.png', 'tempFilePath' => imageFile(0x123456),
    'volumeId' => $volume->id, 'scenario' => Asset::SCENARIO_CREATE,
]);
check($app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
$counts = $service->getStats(missingLimit: 0);
check($counts === ['eligible' => 1, 'generated' => 0, 'missing' => 1, 'missingAssets' => []], 'Wrong count-only stats.');
check(count($service->getStats()['missingAssets']) === 1, 'Missing image not listed.');
check($service->getStats(300)['eligible'] === 0, 'Health check counted a recent upload.');
$jobCount = static fn() => (int)(new Query())->from('{{%queue}}')->where(['description' => "Computing blurhash for asset #{$asset->id}"])->count();
check($jobCount() === 1, 'Asset save did not enqueue a job.');
$asset->propagating = true;
$asset->trigger(Asset::EVENT_AFTER_SAVE, new ModelEvent());
$asset->propagating = false;
check($jobCount() === 1, 'Propagation duplicated work.');
$queue->releaseAll();
$app->getCache()->flush();
$plugin->getSettings()->computeOnDemand = false;
check($service->getBlurhash($asset) === null && $jobCount() === 0, 'Disabled on-demand setting queued work.');
$plugin->getSettings()->computeOnDemand = true;
check($service->getBlurhash($asset) === null && !$service->getHasTransparency($asset), 'Cold template lookup computed inline.');
check((new BlurhashService())->getBlurhash($asset) === null && $jobCount() === 1, 'Separate template lookups duplicated work.');
$readme = file_get_contents(dirname(__DIR__).'/README.md');
check(preg_match('/### Example: Lazy-loaded.*?```twig\R(.*?)```/s', $readme, $example) === 1, 'Missing lazy-load example.');
$renderExample = static fn(Asset $asset) => $app->getView()->renderString($example[1], ['asset' => $asset]);
$html = $renderExample($asset);
check(str_contains($html, 'background-color: #a8a8a8;') && !str_contains($html, 'background-image:'), 'Missing fallback color.');
drain();
$row = BlurhashRecord::findOne(['assetId' => $asset->id]);
check($row !== null && $row->blurhash !== null && !$service->needsCompute($asset), 'First job did not persist a current hash.');
$original = $row->blurhash;
$html = $renderExample($asset);
check(str_contains($html, 'background-color: '.$service->averageColor($original).';')
    && str_contains($html, 'background-image: url(data:image/png;base64,')
    && str_contains($html, 'loading="lazy"'), 'Missing lazy-loaded placeholder.');
$asset->dateModified->setTimezone(new DateTimeZone('Europe/Zurich'));
check(!$service->needsCompute($asset), 'Timezone alone made a record stale.');
BlurhashRecord::updateAll(['sourceDateModified' => '2001-01-01 00:00:00'], ['id' => $row->id]);
check($service->needsCompute($asset), 'Older source time incorrectly skipped.');
(new m261119_000000_normalize_source_time())->safeUp();
check(!$service->needsCompute($asset), 'UTC migration did not fix a legacy row.');
// Simulate a placeholder computed on 1.0.0 before its image was replaced.
BlurhashRecord::updateAll(['sourceDateModified' => null, 'dateUpdated' => '2001-01-01 00:00:00'], ['id' => $row->id]);
(new m260515_000000_add_source_date_modified())->safeUp();
(new m261119_000000_normalize_source_time())->safeUp();
check($service->needsCompute($asset), 'Upgrading marked a stale 1.0.0 placeholder as current.');
check(BlurhashRecord::findOne($row->id)->blurhash === $original, 'Upgrade discarded the placeholder before regeneration.');
$app->getAssets()->replaceAssetFile($asset, imageFile(0xffaa33), 'image.png');
check(BlurhashRecord::findOne($row->id)->blurhash === $original, 'Replacement discarded placeholder before worker.');
drain();
$replacement = BlurhashRecord::findOne($row->id);
check($replacement->blurhash !== $original && $replacement->sourceDateModified === Db::prepareDateForDb($asset->dateModified), 'Replacement did not refresh the existing row.');
BlurhashRecord::updateAll(['sourceDateModified' => '2001-01-01 00:00:00', 'blurhash' => $original], ['id' => $row->id]);
(new ComputeBlurhashJob(['assetId' => $asset->id]))->execute($queue);
check(BlurhashRecord::findOne($row->id)->blurhash === $replacement->blurhash, 'A normal stale job skipped an existing hash.');
check($service->getStats()['generated'] === 1, 'Processed image still reported missing.');

$oldAsset = $app->getAssets()->getAssetById($asset->id);
$svg = tempnam($base, 'logo');
file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="10"><circle r="4"/></svg>');
$app->getAssets()->replaceAssetFile($asset, $svg, 'image.svg');
drain();
$asset = $app->getAssets()->getAssetById($asset->id);
check($asset->mimeType === 'image/svg+xml', 'SVG replacement failed.');
check(BlurhashRecord::findOne(['assetId' => $asset->id]) === null, 'SVG kept the old PNG row.');
// A worker that fetched the PNG before replacement can finish after the save.
$oldAsset->attachBehavior('thumbnail', new class extends yii\base\Behavior {
    public function getBunnyStreamThumbnailBlurhash(): string
    {
        return '000000';
    }
});
$service->computeAndStore($oldAsset, true);
check(BlurhashRecord::findOne(['assetId' => $asset->id]) === null, 'Late worker restored the PNG row.');
// Also cover sites that already have stale records when upgrading.
Db::insert(BlurhashRecord::tableName(), ['assetId' => $asset->id, 'blurhash' => $original, 'hasTransparency' => true]);
(new ComputeBlurhashBatchJob(['assetIds' => [$asset->id], 'siteId' => $asset->siteId, 'force' => true]))->execute($queue);
$reader = new BlurhashService();
check($reader->getBlurhash($asset) === null && !$reader->getHasTransparency($asset), 'SVG exposed stored PNG data.');
check(str_contains($renderExample($asset), 'background-color: #a8a8a8;') && $queue->getTotalJobs() === 0, 'SVG fallback queued work.');
$app->getAssets()->replaceAssetFile($asset, imageFile(0xffaa33), 'image.png');
drain();
check($service->getBlurhash($asset) === $replacement->blurhash, 'Returning to PNG did not regenerate the placeholder.');

// A rename keeps the modification time, so nothing else would refresh a wrong
// placeholder if the worker gave up on the old filename.
$renameAsset = static function (string $filename) use ($app, $asset): void {
    $renamed = $app->getAssets()->getAssetById($asset->id);
    $renamed->newFilename = $filename;
    check($app->getElements()->saveElement($renamed), json_encode($renamed->getErrors()));
};
foreach (['before' => 'early.png', 'after' => 'late.png'] as $moment => $filename) {
    $reading = $app->getAssets()->getAssetById($asset->id);
    BlurhashRecord::updateAll([
        'blurhash' => '000000', 'hasTransparency' => true,
        'sourceDateModified' => Db::prepareDateForDb($reading->dateModified),
    ], ['assetId' => $asset->id]);
    $reading->attachBehavior('rename', new class(static fn() => $renameAsset($filename), $moment === 'after') extends yii\base\Behavior {
        public function __construct(private Closure $rename, private bool $read)
        {
            parent::__construct();
        }

        public function getBunnyStreamThumbnailBlurhash(): ?string
        {
            ($this->rename)();
            return $this->read ? '111111' : null;
        }
    });
    $stored = $service->computeAndStore($reading, true);
    check($stored->blurhash === $replacement->blurhash && !$stored->hasTransparency, "Rename $moment reading kept the wrong placeholder: $stored->blurhash");
    check($queue->getTotalJobs() === 0 && BlurhashRecord::findOne(['assetId' => $asset->id])->blurhash === $replacement->blurhash, "Rename $moment reading was not saved.");
}

// The fixture doesn't run a console route for this stage, so flush the
// filesystem configuration as Craft would at the end of the request.
$app->getProjectConfig()->flush();

// Craft saves the element before the asset. A worker storing the first
// placeholder in between must wait for both instead of deadlocking.
BlurhashRecord::deleteAll(['assetId' => $asset->id]);
$db = $app->getDb();
$save = $db->beginTransaction();
$db->createCommand()->update('{{%elements}}', ['dateUpdated' => '2002-01-01 00:00:00'], ['id' => $asset->id])->execute();
$worker = proc_open([PHP_BINARY, __FILE__, 'compute', (string)$asset->id], [1 => STDOUT, 2 => STDERR], $pipes);
$waiting = static fn() => (int)$db->createCommand("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->queryScalar() === 1;
for ($i = 0; !$waiting(); ++$i) {
    check($i < 300 && proc_get_status($worker)['running'], 'The worker did not wait for the element.');
    usleep(100_000);
}
$db->createCommand()->update('{{%assets}}', ['size' => 1], ['id' => $asset->id])->execute();
$save->commit();
check(proc_close($worker) === 0, 'The worker failed while Craft saved the asset.');
check(BlurhashRecord::findOne(['assetId' => $asset->id])?->blurhash === $replacement->blurhash, 'The first placeholder was not stored.');

if (extension_loaded('imagick')) {
    $replaceGif = static function (Imagick $image) use ($base, $app, $asset, $service): array {
        $file = tempnam($base, 'gif');
        $image->writeImages($file, true);
        $app->getAssets()->replaceAssetFile($asset, $file, 'image.gif');
        drain();
        $hash = $service->getBlurhash($asset);
        check($hash !== null && $asset->mimeType === 'image/gif', 'GIF did not generate a placeholder.');
        return [$hash, $service->averageColor($hash), $service->getHasTransparency($asset)];
    };

    foreach (['blue', 'gradient', 'transparent'] as $scene) {
        $gif = new Imagick();
        if ($scene === 'gradient') {
            $gif->newPseudoImage(400, 300, 'gradient:orange-green');
        } else {
            $gif->newImage(200, 150, $scene === 'blue' ? '#1e78dc' : 'transparent');
            $square = new ImagickDraw();
            $square->setFillColor('white');
            $square->rectangle(5, 5, 25, 25);
            $gif->drawImage($square);
        }
        $gif->setImageFormat('gif');
        $still = $replaceGif($gif);
        check($still[2] === ($scene === 'transparent' && $app->getImages()->getIsImagick()), "Unexpected still transparency for $scene.");
        foreach (['full', 'fragment', 'transparent fragment'] as $kind) {
            $animation = clone $gif;
            if ($kind === 'full') {
                $animation->addImage($gif);
            } else {
                $animation->newImage(51, 21, $kind === 'fragment' ? 'white' : 'transparent', 'gif');
                $animation->setImagePage($gif->getImageWidth(), $gif->getImageHeight(), 5, 5);
                $dot = new ImagickDraw();
                $dot->setFillColor('red');
                $dot->point(40, 10);
                $animation->drawImage($dot);
            }
            $actual = $replaceGif($animation);
            check($actual === $still, "$scene $kind differs from the first frame: ".json_encode([$still, $actual]));
        }
    }
    $app->getAssets()->replaceAssetFile($asset, imageFile(0xffaa33), 'image.png');
    drain();
}

echo "Asset lifecycle, queue, migration and reporting checks passed.\n";

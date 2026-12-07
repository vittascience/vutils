<?php

namespace Utils\Controller;

use Exception;
use Aws\S3\S3Client;
use User\Entity\User;
use GuzzleHttp\Client;
use OpenStack\OpenStack;
use User\Entity\Regular;
use Utils\Entity\UserAssets;
use OpenStack\Identity\v3\Api;
use Aws\S3\Exception\S3Exception;
use Utils\Entity\GenerativeAssets;
use Utils\Entity\UserLikeImage;
use Utils\Entity\GenerativeAssetsReport;
use Utils\Entity\Competitions;
use Utils\Entity\Games;
use Utils\Traits\UtilsAssetsTrait;
use User\Traits\UtilsTrait;
use OpenStack\Identity\v3\Models\Token;
use Interfaces\Entity\Project;

class ControllerUserAssets
{
    use UtilsAssetsTrait;
    protected $client;
    protected $token;
    protected $openstack;
    protected $target;
    protected $actions;
    protected $entityManager;
    protected $user;
    // Actions reachable without a session (anonymous IA pages); any other action requires one.
    protected const PUBLIC_ACTIONS = [
        "adacraft",
        "ai-get",
        "ai-get-imgs",
        "ai-get-sounds",
        "get_one_creator_generative_assets",
        "get_public_generative_assets_per_page",
        "get_best_assets_of_this_week",
        "get_assets_of_game",
        "increment_like_generative_assets",
        "decrement_like_generative_assets",
        "is_image_liked_by_user",
        "get_list_of_my_favorite_generative_assets_per_page",
        "get_generative_assets_length",
        "get_public_generative_assets_by_id",
        "get_public_generative_assets_by_ids",
        "check_duplicate_generative_assets",
        "get_concours_generative_assets_per_page",
        "get_competition_assets_by_key",
        "get_all_competition",
        "get_all_games",
        "get_current_game",
        "get-audio-tts",
        "put-audio-tts",
        "update-audio-tts",
        "delete-audio-tts",
    ];
    // llm-interfacer server-to-server calls, authenticated by VS_NODE_SECRET instead of a session.
    protected const NODE_ACTIONS = [
        "generative_assets",
        "update_creation_steps",
    ];
    protected const REPORTS_PER_HOUR = 5;
    protected const ADMIN_ACTIONS = [
        "get_list_of_non_reviewed_generative_assets",
        "get_total_page_of_non_reviewed_generative_assets",
        "get_list_of_all_generative_assets",
        "get_reviewed_generative_assets_length",
        "get_total_count_of_anormal_assets",
        "get_list_of_anormal_assets",
        "update_validation_for_generative_asset",
        "admin-delete-from-scaleway",
        "get_pending_generative_asset_reports",
        "count_pending_generative_asset_reports",
        "restore_reported_generative_asset",
        "delete_reported_generative_asset",
    ];
    protected $clientS3;
    protected $bucket;
    protected $bucketGenerativeAssets;
    protected $bucketGenerativeAssetsEndpoint;
    protected $oneMonthAgo;
    protected $oneWeekAgo;
    protected $today;
    protected $ttsBucket;
    protected $ttsSecretKey;

    public function __construct($entityManager, $user)
    {
        $this->client = new Client(['base_uri' => 'https://auth.cloud.ovh.net/v3/']);
        $this->token = new Token($this->client, new Api());
        $this->createTokenAndOpenStack($_ENV['VS_CLOUD_NAME'], $_ENV['VS_CLOUD_PASS'], $_ENV['VS_CLOUD_TENANT']);
        $this->target = empty($_GET["target"]) ? null : htmlspecialchars($_GET["target"]);
        $this->entityManager = $entityManager;
        $this->user = $user;
        $this->bucketGenerativeAssetsEndpoint = "https://vittai-generative-assets.s3.fr-par.scw.cloud/";
        $this->bucketGenerativeAssets = "vittai-generative-assets";
        $this->clientS3 = new S3Client([
            'credentials' => [
                'key' => $_ENV['VS_S3_KEY'],
                'secret' => $_ENV['VS_S3_SECRET']
            ],
            'region' => 'fr-par',
            'version' => 'latest',
            'endpoint' => 'https://s3.fr-par.scw.cloud',
            'signature_version' => 'v4'
        ]);
        $this->bucket = "vittai-assets";
        if (isset($_ENV['VS_S3_BUCKET'])) {
            if (!empty($_ENV['VS_S3_BUCKET'])) {
                $this->bucket = $_ENV['VS_S3_BUCKET'];
            }
        }

        $this->oneMonthAgo = (new \DateTime())->modify('-1 month');
        $this->oneWeekAgo = (new \DateTime())->modify('-7 days');
        $this->today = (new \DateTime())->modify('today');
        $this->ttsBucket = empty($_ENV['VS_S3_TTS_BUCKET']) ? "vittai-tts" : $_ENV['VS_S3_TTS_BUCKET'];
        $this->ttsSecretKey = empty($_ENV['VS_S3_SECRET_HASH_KEY']) ? 'default_secret_key_dev' : $_ENV['VS_S3_SECRET_HASH_KEY'];
    }

    public function action($action, $data = [])
    {
        $this->actions = array(
            'adacraft' => function () {
                if ($_SERVER['REQUEST_METHOD'] == "PUT" || $_SERVER['REQUEST_METHOD'] == "POST") {
                    $data = file_get_contents('php://input');
                    $name = $_GET["name"];

                    if (md5($data) == pathinfo($name)["filename"]) {
                        $options = [
                            'name'    => $name,
                            'content' => $data,
                        ];
                        /** @var \OpenStack\ObjectStore\v1\Models\StorageObject $object */
                        $objectUp = $this->openstack->objectStoreV1()
                            ->getContainer('scratch-assets')
                            ->createObject($options);
                    } else {
                        echo "Le fichier n'est pas valide.";
                    }
                } else if ($_SERVER['REQUEST_METHOD'] == "GET") {

                    $name = $_GET["name"];

                    /** @var \OpenStack\ObjectStore\v1\Models\StorageObject $object */
                    $object = $this->openstack->objectStoreV1()
                        ->getContainer('scratch-assets')
                        ->getObject($name)
                        ->download();

                    echo $object->getContents();
                }
            },
            "get" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "GET") {
                    $name = $_GET["name"];
                    $isPublic = $this->isTheAssetPublic($name);
                    $assetOwner = $this->isUserLinkedToAsset($this->user['id'], $name);
                    if ($isPublic || $assetOwner) {
                        $objExist = $this->openstack->objectStoreV1()->getContainer($this->target)->objectExists($name);
                        if ($objExist) {
                            $objectUp = $this->openstack->objectStoreV1()->getContainer($this->target)->getObject($name);
                            $dataType = $this->dataTypeFromExtension($_GET["name"]);
                            if (!$dataType) {
                                return [
                                    "success" => false,
                                    "message" => "File type not supported.",
                                ];
                            }
                            $base64 = 'data:' . $dataType . ';base64,' . base64_encode($objectUp->download()->getContents());
                            return [
                                "success" => true,
                                "content" => $base64,
                            ];
                        }
                        return ["success" => false];
                    } else {
                        return [
                            "success" => false,
                            "message" => "You don't have access to this file.",
                        ];
                    }
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "put" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "PUT") {
                    $content = file_get_contents('php://input');
                    $randomKey = md5(uniqid(rand(), true));
                    $name = $randomKey . '-' . $_GET["name"];
                    $isPublic = $_GET["isPublic"] == "true" ? true : false;
                    $dataType = $this->dataTypeFromExtension($_GET["name"]);
                    if (!$dataType) {
                        return [
                            "success" => false,
                            "message" => "File type not supported.",
                        ];
                    }
                    $decoded = $this->decodeDataUri($content);
                    if ($decoded === null) {
                        return [
                            "success" => false,
                            "message" => "Invalid content.",
                        ];
                    }
                    $options = [
                        'name'    => $name,
                        'content' => $decoded,
                    ];

                    $this->openstack->objectStoreV1()->getContainer($this->target)->createObject($options);
                    $this->linkAssetToUser($this->user['id'], $name, $isPublic);
                    return [
                        "name" => $name,
                        "success" => true
                    ];
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "delete" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "DELETE") {
                    $name = $_GET["name"];
                    $authorization = $this->isUserLinkedToAsset($this->user['id'], $name);
                    if ($authorization) {
                        $objExist = $this->openstack->objectStoreV1()->getContainer($this->target)->objectExists($name);
                        if ($objExist) {
                            $this->openstack->objectStoreV1()->getContainer($this->target)->getObject($name)->delete();
                            $this->deleteUserLinkAsset($this->user['id'], $name);
                            return [
                                "name" => $name,
                                "success" => true
                            ];
                        } else {
                            return [
                                "message" => "Object not found",
                                "success" => false
                            ];
                        }
                    } else {
                        return [
                            "success" => false,
                            "message" => "You are not authorized to delete this asset.",
                        ];
                    }
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "update" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "PUT") {
                    $name = $_GET["name"];
                    $authorization = $this->isUserLinkedToAsset($this->user['id'], $name);
                    if ($authorization) {
                        $objExist = $this->openstack->objectStoreV1()->getContainer($this->target)->objectExists($name);
                        if ($objExist) {
                            $decoded = $this->decodeDataUri(file_get_contents('php://input'));
                            if ($decoded === null) {
                                return [
                                    "success" => false,
                                    "message" => "Invalid content.",
                                ];
                            }
                            $options = [
                                'name'    => $name,
                                'content' => $decoded,
                            ];

                            $dataType = $this->dataTypeFromExtension($_GET["name"]);
                            if (!$dataType) {
                                return [
                                    "success" => false,
                                    "message" => "File type not supported.",
                                ];
                            }

                            //$this->openstack->objectStoreV1()->getContainer($this->target)->getObject($name)->delete();
                            $this->openstack->objectStoreV1()->getContainer($this->target)->createObject($options);

                            return [
                                "name" => $name,
                                "success" => true
                            ];
                        } else {
                            return [
                                "message" => "Object not found",
                                "success" => false
                            ];
                        }
                    } else {
                        return [
                            "message" => "You are not allowed to update this asset",
                            "success" => false
                        ];
                    }
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-put" => function () {
                $key = empty($_GET["key"]) ? null : $_GET["key"];
                $isPublic = true;
                $randomKey = md5(uniqid(rand(), true));
                $urlToReturn = [];
                $key = !empty($key) ? $key : $randomKey;

                $fileNames = [
                    "bin" => "$key-model.weights.bin",
                    "json" => "$key-model.json",
                ];

                foreach ($fileNames as $k => $file) {
                    if ($k == "json") {
                        $extension = 'text/json';
                    } else {
                        $extension = 'application/octet-stream';
                    }
                    $urlToReturn[] = $this->getUrlUpload($file, $this->bucket, $extension);
                    $this->linkAssetToUser($this->user['id'], $file, $isPublic);
                }

                return [
                    "success" => true,
                    "urls" => $urlToReturn,
                    "key" => $key,
                ];
            },
            "ai-put-meta" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "PUT") {
                    $key = $_GET["key"];
                    $name = $key . '-' . $_GET["name"];
                    $isPublic = $_GET["isPublic"] == "true" ? true : false;
                    $dataType = $this->dataTypeFromExtension($_GET["name"]);
                    if (!$dataType) {
                        return [
                            "success" => false,
                            "message" => "File type not supported.",
                        ];
                    }

                    $metaUrl = $this->getUrlUpload($name, $this->bucket, 'text/json');
                    $this->linkAssetToUser($this->user['id'], $name, $isPublic);

                    return [
                        "success" => true,
                        "metaUrl" => $metaUrl,
                        "key" => $key,
                    ];
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-get" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "GET") {
                    $key = $_GET["key"];
                    $filesNames = [
                        "meta" => "$key-metadata.json",
                        "json" => "$key-model.json",
                        "bin" => "$key-model.weights.bin",
                    ];
                    $urlsToGet = [];
                    foreach ($filesNames as $fileName) {

                        $isPublic = $this->isTheAssetPublic($fileName);
                        $assetOwner = false;
                        if (!empty($this->user)) {
                            $assetOwner = $this->isUserLinkedToAsset($this->user['id'], $fileName);
                        }

                        if ($isPublic || $assetOwner) {
                            $cmd = $this->clientS3->getCommand('GetObject', [
                                'Bucket' => $this->bucket,
                                'Key' => $fileName
                            ]);
                            $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');


                            $urlsToGet[] = [
                                "key" => $fileName,
                                "url" => (string) $request->getUri(),
                            ];
                        }
                    }

                    return [
                        "success" => true,
                        "urls" => $urlsToGet
                    ];
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-delete" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "DELETE") {
                    $key = $_GET["key"];
                    $filesNames = [
                        "meta" => "$key-metadata.json",
                        "json" => "$key-model.json",
                        "bin" => "$key-model.weights.bin",
                    ];

                    foreach ($filesNames as $fileName) {
                        $isPublic = $this->isTheAssetPublic($fileName);
                        $assetOwner = $this->isUserLinkedToAsset($this->user['id'], $fileName);
                        if ($isPublic || $assetOwner) {
                            $objExist = $this->openstack->objectStoreV1()->getContainer('ai-assets')->objectExists($fileName);
                            if ($objExist) {
                                $this->openstack->objectStoreV1()->getContainer('ai-assets')->getObject($fileName)->delete();
                                $this->deleteUserLinkAsset($this->user['id'], $fileName);
                            }
                        }
                    }

                    return [
                        "success" => true,
                    ];
                } else {
                    return [
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-upload-imgs" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    if (empty($_SESSION['id'])) {
                        return [
                            "success" => false,
                            "error" => "User not connected",
                        ];
                    }
                    $request = !empty($_POST['data']) ? $_POST['data'] : null;
                    // images is omitted by jQuery when the project has none left
                    $images = $request['images'] ?? [];
                    if (!is_array($request) || !is_array($images)) {
                        return [
                            "success" => false,
                            "error" => "Invalid data",
                        ];
                    }
                    $key = array_key_exists('key', $request) ? $request['key'] : null;

                    if (!$key) {
                        $key = md5(uniqid(rand(), true));
                    }

                    try {
                        $imagesToDelete = [];
                        $linkToDelete = [];
                        // get all linked image with the user who start by the key
                        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                        $existingImages = $this->entityManager->getRepository(UserAssets::class)->getUserAssetsQueryBuilderWithPrefixedKey($key, $user);
                        $imagesUrl = [];

                        $toDelete = true;
                        foreach ($existingImages as $existingImage) {
                            foreach ($images as $image) {
                                if (str_contains($existingImage->getLink(), $image['id'])) {
                                    $toDelete = false;
                                }
                            }
                            if ($toDelete) {
                                $imagesToDelete[] = ['Key' => $existingImage->getLink()];
                                $linkToDelete[] = $existingImage;
                            }
                        }

                        // Delete all image that are not in the new list
                        if (!empty($imagesToDelete)) {
                            $this->deleteMultipleAssetsS3($imagesToDelete, $this->bucket);
                        }

                        if (!empty($linkToDelete)) {
                            foreach ($linkToDelete as $link) {
                                $this->entityManager->remove($link);
                            }
                            $this->entityManager->flush();
                        }

                        foreach ($images as $image) {
                            $imageExist = false;
                            foreach ($existingImages as $existingImage) {
                                if ($existingImage->getLink() == $key . '-' . $image['id'] . '.png') {
                                    $imageExist = true;
                                }
                            }
                            if ($image['update'] == 'false' || $image['update'] == 'true' && !$imageExist) {
                                $name = $key . '-' . $image['id'] . '.png';
                                $imagesUrl[] = $this->getUrlUpload($name, $this->bucket, 'image/png');
                                $this->linkAssetToUser($this->user['id'], $name, true);
                            } else if ($image['update'] == 'true') {
                                $imagesUrl[] = false;
                            }
                        }

                        return [
                            "success" => true,
                            "urls" => $imagesUrl,
                            "key" => $key,
                        ];
                    } catch (Exception $e) {
                        return [
                            "success" => false,
                            "error" => $e->getMessage(),
                        ];
                    }
                } else {
                    return [
                        "success" => false,
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-get-imgs" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $key = !empty($_POST['key']) ? $_POST['key'] : null;

                    if (!$key) {
                        return [
                            "success" => false,
                            "message" => "No key provided",
                        ];
                    }

                    if (!$this->isValidAssetKey($key)) {
                        return [
                            "success" => false,
                            "message" => "invalid_key",
                        ];
                    }

                    $imagesToGet = [];
                    // get all linked image with the user who start by the key
                    $existingImagesFromS3 = $this->listObjectsFromBucket($this->bucket, $key);

                    if ($existingImagesFromS3 && !empty($existingImagesFromS3['Contents'])) {
                        foreach ($existingImagesFromS3['Contents'] as $image) {
                            $cmd = $this->clientS3->getCommand('GetObject', [
                                'Bucket' => $this->bucket,
                                'Key' => $image['Key']
                            ]);
                            $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');

                            $imagesToGet[] = [
                                "key" => $image['Key'],
                                "url" => (string) $request->getUri(),
                            ];
                        }
                    }
                    return [
                        "success" => true,
                        "images" => $imagesToGet,
                    ];
                } else {
                    return [
                        "success" => false,
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-upload-sounds" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $request = !empty($_POST['data']) ? $_POST['data'] : null;
                    $key = array_key_exists('key', $request) ? $request['key'] : null;
                    $sounds = $request['sounds'];

                    if (!$key) {
                        $key = md5(uniqid(rand(), true));
                    }

                    try {
                        $soundsToDelete = [];
                        $linkToDelete = [];
                        $soundUrl = [];
                        // get all linked image with the user who start by the key
                        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                        $existingSounds = $this->entityManager->getRepository(UserAssets::class)->getUserAssetsQueryBuilderWithPrefixedKey($key, $user);

                        $toDelete = true;
                        foreach ($existingSounds as $existingSound) {
                            foreach ($sounds as $sound) {
                                if (str_contains($existingSound->getLink(), $sound['id'])) {
                                    $toDelete = false;
                                }
                            }
                            if ($toDelete) {
                                $soundsToDelete[] = ['Key' => $existingSound->getLink()];
                                $linkToDelete[] = $existingSound;
                            }
                        }

                        // Delete all image that are not in the new list
                        if (!empty($soundsToDelete)) {
                            $this->deleteMultipleAssetsS3($soundsToDelete, $this->bucket);
                        }

                        if (!empty($linkToDelete)) {
                            foreach ($linkToDelete as $link) {
                                $this->entityManager->remove($link);
                            }
                            $this->entityManager->flush();
                        }

                        foreach ($sounds as $sound) {
                            $existingSoundBool = false;
                            foreach ($existingSounds as $existingSound) {
                                if ($existingSound->getLink() == $key . '-' . $sound['id'] . '.json') {
                                    $existingSoundBool = true;
                                }
                            }
                            if ($sound['update'] == 'false' || $sound['update'] == 'true' && !$existingSoundBool) {
                                $name = $key . '-' . $sound['id'] . '.json';
                                $soundUrl[] = $this->getUrlUpload($name, $this->bucket, 'application/json');
                                $this->linkAssetToUser($this->user['id'], $name, true);
                            } else if ($sound['update'] == 'true') {
                                $soundUrl[] = false;
                            }
                        }

                        return [
                            "success" => true,
                            "urls" => $soundUrl,
                            "key" => $key,
                        ];
                    } catch (Exception $e) {
                        return [
                            "success" => false,
                            "error" => $e->getMessage(),
                        ];
                    }
                } else {
                    return [
                        "success" => false,
                        "error" => "Method not allowed",
                    ];
                }
            },
            "ai-get-sounds" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $key = !empty($_POST['key']) ? $_POST['key'] : null;

                    if (!$key) {
                        return [
                            "success" => false,
                            "message" => "No key provided",
                        ];
                    }

                    if (!$this->isValidAssetKey($key)) {
                        return [
                            "success" => false,
                            "message" => "invalid_key",
                        ];
                    }

                    $soundsToGet = [];
                    // get all linked image with the user who start by the key
                    $existingSounds = $this->listObjectsFromBucket($this->bucket, $key);

                    if ($existingSounds && !empty($existingSounds['Contents'])) {
                        foreach ($existingSounds['Contents'] as $sound) {
                            $cmd = $this->clientS3->getCommand('GetObject', [
                                'Bucket' => $this->bucket,
                                'Key' => $sound['Key']
                            ]);
                            $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');

                            $soundsToGet[] = [
                                "key" => $sound['Key'],
                                "url" => (string) $request->getUri(),
                            ];
                        }
                    }
                    return [
                        "success" => true,
                        "sounds" => $soundsToGet,
                    ];
                } else {
                    return [
                        "success" => false,
                        "error" => "Method not allowed",
                    ];
                }
            },
            "delete-assets" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $keys = !empty($_POST['keys']) ? $_POST['keys'] : null;
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);

                    foreach ($keys as $key) {
                        $check = $this->checkKeyAndUser($key, $user);
                        if ($check['success'] == false) {
                            return $check;
                        }
                    }

                    $assetsDeleted = [];
                    $assetsS3Deleted = [];
                    $linkToDelete = [];
                    // get all linked image with the user who start by the key
                    foreach ($keys as $key) {
                        $existingAssets = $this->entityManager->getRepository(UserAssets::class)->getUserAssetsQueryBuilderWithPrefixedKey($key, $user);
                        foreach ($existingAssets as $asset) {
                            $assetsS3Deleted[] = ['Key' => $asset->getLink()];
                            $linkToDelete[] = $asset;
                        }
                    }
                    if (!empty($linkToDelete)) {
                        foreach ($linkToDelete as $link) {
                            $this->entityManager->remove($link);
                        }
                        $this->entityManager->flush();
                    }

                    if (!empty($assetsS3Deleted)) {
                        $this->deleteMultipleAssetsS3($assetsS3Deleted, $this->bucket);
                    }

                    return [
                        "success" => true,
                        "assets" => $assetsDeleted,
                        "assetsS3" => $assetsS3Deleted,
                    ];
                } else {
                    return [
                        "success" => false,
                        "error" => "Method not allowed",
                    ];
                }
            },
            "duplicate-assets" => function () {
                UtilsAssetsTrait::duplicateAssets($this->entityManager, []);
            },
            "generative_assets" => function () {
                try {
                    $name = array_key_exists('name', $_POST) ? $_POST['name'] : null;
                    $user = array_key_exists('user', $_POST) ? (int)$_POST['user'] : null;
                    $prompt = array_key_exists('prompt', $_POST) ? $_POST['prompt'] : null;
                    $negativePrompt = array_key_exists('negativePrompt', $_POST) ? $_POST['negativePrompt'] : null;
                    $width = array_key_exists('width', $_POST) ? htmlspecialchars($_POST['width']) : null;
                    $height = array_key_exists('height', $_POST) ? htmlspecialchars($_POST['height']) : null;
                    $cfgScale = array_key_exists('cfgScale', $_POST) ? htmlspecialchars($_POST['cfgScale']) : null;
                    $modelName = array_key_exists('modelName', $_POST) ? htmlspecialchars($_POST['modelName']) : null;
                    $creationSteps = array_key_exists('creationSteps', $_POST) ? $_POST['creationSteps'] : null;
                    $isCompetition = array_key_exists('isCompetition', $_POST) ? $_POST['isCompetition'] : null;
                    $isCompetition = $isCompetition == 'false' ? 0 : 1;
                    // Classroom (IAG) creations are always private
                    $isPrivate = ($_POST['isPrivate'] ?? '') === 'true';
                    $score = array_key_exists('score', $_POST) ? $_POST['score'] : null;
                    $totalMs = array_key_exists('totalMs', $_POST) ? htmlspecialchars($_POST['totalMs']) : null;
                    $inferenceMs = array_key_exists('inferenceMs', $_POST) ? htmlspecialchars($_POST['inferenceMs']) : null;

                    $timeFromCreation = [
                        'totalMs' => $totalMs,
                        'inferenceMs' => $inferenceMs,
                    ];

                    $lng = $_COOKIE['lang'] ?? 'en';
                    if (!$name) {
                        return [
                            "success" => false,
                            "message" => "No name provided",
                        ];
                    }

                    /* To add in future update */
                    //$isDuplicable = $this->isCreationStepsDuplicable($creationSteps);
                    $dateNow = new \DateTime('now', new \DateTimeZone('Europe/Paris'));

                    $userCheck = null;
                    if (!empty($user)) {
                        $userBase = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $user]);
                        if ($userBase) {
                            $userCheck = $userBase;
                        }
                    }

                    $isDuplicate = $this->findGenerativeAssetDuplicates($prompt, $negativePrompt, $width, $height, $cfgScale, $modelName);
                    if ($isDuplicate) {
                        $mostRecent = $isDuplicate[0];
                        $mostRecent->setCreationSteps($creationSteps);
                        $this->entityManager->persist($mostRecent);
                        $this->entityManager->flush();

                        return [
                            "success" => true,
                            "message" => "generative_asset_updated",
                        ];
                    } else {
                        $isPremiumUser = false;
                        if ($userCheck !== null) {
                            $restrictions = UtilsTrait::getUserRestrictions($this->entityManager, $userCheck->getId());
                            $isPremiumUser = !empty($restrictions['premium']) && $restrictions['premium'] === true;
                        }
                        $isPublic = !$isPremiumUser && !$isPrivate;

                        $generativeAsset = new GenerativeAssets();
                        $generativeAsset->setName($name);
                        $generativeAsset->setUser($userCheck);
                        $generativeAsset->setCreatedAt($dateNow);
                        $generativeAsset->setPrompt($prompt);
                        $generativeAsset->setIsPublic($isPublic);
                        $generativeAsset->setNegativePrompt($negativePrompt);
                        $generativeAsset->setLang($lng);
                        $generativeAsset->setWidth($width);
                        $generativeAsset->setHeight($height);
                        if ($cfgScale) {
                            $generativeAsset->setCfgScale($cfgScale);
                        }
                        $generativeAsset->setLikes(0);
                        $generativeAsset->setModelName($modelName);
                        $generativeAsset->setAdminReview(false);
                        $generativeAsset->setCreationSteps($creationSteps);
                        $generativeAsset->setIsCompetition($isCompetition);
                        /* To add in future update */
                        //$generativeAsset->setIsDuplicable($isDuplicable);
                        $generativeAsset->setScore($score);
                        $generativeAsset->setTime(json_encode($timeFromCreation));
                        $this->entityManager->persist($generativeAsset);
                        $this->entityManager->flush();

                        return [
                            "success" => true,
                            "message" => "generative_asset_created",
                        ];
                    }
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
             "update_creation_steps" => function () {

                try {
                    $name = array_key_exists('name', $_POST) ? $_POST['name'] : null;
                    $creationSteps = array_key_exists('creationSteps', $_POST) ? $_POST['creationSteps'] : null;
                    if (!$name) {
                        return [
                            "success" => false,
                            "message" => "No name provided",
                        ];
                    }

                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['name' => $name]);

                    if (!$generativeAsset) {
                        return [
                            "success" => false,
                            "message" => "Asset not found",
                        ];
                    }

                    $generativeAsset->setCreationSteps($creationSteps);
                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->flush();

                    return [
                        "success" => true,
                        "message" => "creation_steps_updated",
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_my_generative_assets" => function () {
                try {
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    $page = array_key_exists('page', $_POST) ? htmlspecialchars($_POST['page']) : null;
                    $filter = array_key_exists('filter', $_POST) ? htmlspecialchars($_POST['filter']) : null;
                    $limit = 20;
                    $repository = $this->entityManager->getRepository(GenerativeAssets::class);
                    $assets = $this->getMyGenerativeAssetsByFilters($filter, $page, $limit, $user);
                    $countAssets = $this->getCountGenerativeAssetsByFilters($filter, $repository, true, $user, null);
                    $myLikedImages = $this->entityManager->getRepository(UserLikeImage::class)->getIdsOfMyLikedAssets($user);
                    // Convertir les IDs des images likées en un tableau simple pour une recherche rapide
                    $likedImageIds = array_column($myLikedImages, 'id');
                    // Ajouter l'information "isLiked" directement dans les assets
                    foreach ($assets as &$asset) {
                        $asset['isLiked'] = in_array($asset['id'], $likedImageIds, true);
                    }

                    return [
                        "success" => true,
                        "assets" => $assets,
                        "length" => $countAssets
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_one_creator_generative_assets" => function () {
                try {
                    $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;

                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $id]);
                    if (!$user) {
                        return [
                            "success" => false,
                            "message" => "user_not_found",
                        ];
                    }


                    $creatorAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findBy(['user' => $user, 'isPublic' => true]);

                    if (!$creatorAssets) {
                        return [
                            "success" => false,
                            "message" => "not_found",
                        ];
                    }

                    $assetsUrls = [];
                    foreach ($creatorAssets as $asset) {
                        $assetsUrls[] = [
                            "id" => $asset->getId(),
                            "url" => $this->bucketGenerativeAssetsEndpoint . $asset->getName(),
                            "likes" => $asset->getLikes(),
                            "createdAt" => $asset->getCreatedAt()->format('Y-m-d H:i:s'),
                            "prompt" => $asset->getPrompt(),
                            "negativePrompt" => $asset->getNegativePrompt(),
                            "width" => (int)$asset->getWidth(),
                            "height" => (int)$asset->getHeight(),
                            "cfgScale" => $asset->getCfgScale(),
                            "modelName" => $asset->getModelName(),
                        ];
                    }

                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_public_generative_assets_per_page" => function () {
                try {
                    $page = array_key_exists('page', $_POST) ? htmlspecialchars($_POST['page']) : null;
                    $filter = array_key_exists('filter', $_POST) ? htmlspecialchars($_POST['filter']) : null;
                    $limit = 20;
                    $repository = $this->entityManager->getRepository(GenerativeAssets::class);
                    $assets = $this->getGenerativeAssetsByFilters($filter, $page, $limit, $repository);
                    $countAssets = $this->getCountGenerativeAssetsByFilters($filter, $repository, false, false, true);

                    $myLikedImages = [];
                    if (!empty($_SESSION['id'])) {
                        $user = $this->entityManager->getRepository(User::class)->find($_SESSION['id']);
                        $myLikedImages = $this->entityManager->getRepository(UserLikeImage::class)->getIdsOfMyLikedAssets($user);

                        // Convertir les IDs des images likées en un tableau simple pour une recherche rapide
                        $likedImageIds = array_column($myLikedImages, 'id');

                        // Ajouter l'information "isLiked" directement dans les assets
                        foreach ($assets as &$asset) {
                            $asset['isLiked'] = in_array($asset['id'], $likedImageIds, true);
                        }
                    } else {
                        // Si l'utilisateur n'est pas connecté, aucune image n'est likée
                        foreach ($assets as &$asset) {
                            $asset['isLiked'] = false;
                        }
                    }
                    return [
                        "success" => true,
                        "assets" => $assets,
                        "length" => $countAssets,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_best_assets_of_this_week" => function () {
                try {
                    $limit = 10;
                    $weekOffset = 1;
                    $start = array_key_exists('start', $_POST) ? htmlspecialchars($_POST['start']) : null;
                    $end = array_key_exists('end', $_POST) ? htmlspecialchars($_POST['end']) : null;
                    $from = array_key_exists('from', $_POST) ? htmlspecialchars($_POST['from']) : null;

                    $assets = $this->getBestAssetsOfThisWeek($start, $end, $limit, $from);
                    $allAssets = $this->entityManager->getRepository(Competitions::class)->getTotalOfTheWeekCompetition($start, $end);
                    $myLikedImages = [];
                    if (!empty($_SESSION['id'])) {
                        $user = $this->entityManager->getRepository(User::class)->find($_SESSION['id']);
                        $myLikedImages = $this->entityManager->getRepository(UserLikeImage::class)->getIdsOfMyLikedAssets($user);

                        // Convertir les IDs des images likées en un tableau simple pour une recherche rapide
                        $likedImageIds = array_column($myLikedImages, 'id');

                        // Ajouter l'information "isLiked" directement dans les assets
                        foreach ($assets as &$asset) {
                            $asset['isLiked'] = in_array($asset['id'], $likedImageIds, true);
                        }
                    } else {
                        // Si l'utilisateur n'est pas connecté, aucune image n'est likée
                        foreach ($assets as &$asset) {
                            $asset['isLiked'] = false;
                        }
                    }
                    return [
                        "success" => true,
                        "assets" => $assets,
                        "length" => count($assets),
                        "allweekAssetsLength" => $allAssets
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },

            "get_assets_of_game" => function () {
                try {
                    $limit = 10;
                    $weekOffset = 1;
                    $start = array_key_exists('start', $_POST) ? htmlspecialchars($_POST['start']) : null;
                    $end = array_key_exists('end', $_POST) ? htmlspecialchars($_POST['end']) : null;
                    $from = array_key_exists('from', $_POST) ? htmlspecialchars($_POST['from']) : null;
                    $assets = $this->getAssetsOfGame($start, $end, $limit, $from);
                    $allAssets = $this->entityManager->getRepository(Games::class)->getTotalOfTheGame($start, $end);
                    $myLikedImages = [];
                    if (!empty($_SESSION['id'])) {
                        $user = $this->entityManager->getRepository(User::class)->find($_SESSION['id']);
                        $myLikedImages = $this->entityManager->getRepository(UserLikeImage::class)->getIdsOfMyLikedAssets($user);

                        // Convertir les IDs des images likées en un tableau simple pour une recherche rapide
                        $likedImageIds = array_column($myLikedImages, 'id');

                        // Ajouter l'information "isLiked" directement dans les assets
                        foreach ($assets as &$asset) {
                            $asset['isLiked'] = in_array($asset['id'], $likedImageIds, true);
                        }
                    } else {
                        // Si l'utilisateur n'est pas connecté, aucune image n'est likée
                        foreach ($assets as &$asset) {
                            $asset['isLiked'] = false;
                        }
                    }
                    return [
                        "success" => true,
                        "assets" => $assets,
                        "length" => count($assets),
                        "allweekAssetsLength" => $allAssets
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "increment_like_generative_assets" => function () {
                try {
                    $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                    if (!$generativeAsset) {
                        return ["success" => false, "message" => "asset_not_found"];
                    }

                    if (!empty($_SESSION['id'])) {
                        // check if the image is already liked by the user
                        $isImageLiked = $this->entityManager->getRepository(UserLikeImage::class)->findOneBy(['user' => $_SESSION['id'], 'generativeAssets' => $generativeAsset]);
                        if (!$isImageLiked) {
                            $likes = $generativeAsset->getLikes();
                            $generativeAsset->setLikes($likes + 1);
                            $this->entityManager->persist($generativeAsset);

                            $dateNow = new \DateTime('now', new \DateTimeZone('Europe/Paris'));
                            $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                            $userLikeImage = new UserLikeImage();
                            $userLikeImage->setUser($user);
                            $userLikeImage->setImg($generativeAsset);
                            $userLikeImage->setLikedAt($dateNow);
                            $this->entityManager->persist($userLikeImage);
                            $this->entityManager->flush();
                        }
                    } else {
                        $likes = $generativeAsset->getLikes();
                        $generativeAsset->setLikes($likes + 1);
                        $this->entityManager->persist($generativeAsset);
                        $this->entityManager->flush();
                    }

                    return [
                        "success" => true,
                        "likes" => $generativeAsset->getLikes(),
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "decrement_like_generative_assets" => function () {
                try {
                    $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                    if (!$generativeAsset) {
                        return ["success" => false, "message" => "asset_not_found"];
                    }

                    $likes = $generativeAsset->getLikes();
                    if ($likes == 0) {
                        return [
                            "success" => false,
                            "message" => "You can't have negative likes.",
                        ];
                    }

                    if (!empty($_SESSION['id'])) {
                        // remove the UserLikeImage if exist
                        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                        $isImageLiked = $this->entityManager->getRepository(UserLikeImage::class)->findOneBy(['user' => $user, 'generativeAssets' => $generativeAsset]);
                        if ($isImageLiked) {
                            $this->entityManager->remove($isImageLiked);
                            $this->entityManager->flush();
                        }
                    }

                    $generativeAsset->setLikes($likes - 1);
                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->flush();
                    return [
                        "success" => true,
                        "likes" => $generativeAsset->getLikes(),
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "synchronise_like_with_local_db" => function () {
                try {
                    if (!empty($_SESSION['id'])) {
                        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                        $ids = array_key_exists('ids', $_POST) ? $_POST['ids'] : null;
                        $dateNow = new \DateTime('now', new \DateTimeZone('Europe/Paris'));
                        $myLikedImages = $this->entityManager->getRepository(UserLikeImage::class)->findBy(['user' => $user]);

                        foreach ($ids as $id) {
                            // check if the image is in the $myLikedImages with the id
                            $isLiked = false;
                            foreach ($myLikedImages as $myLikedImage) {
                                if ($myLikedImage->getImage()->getId() == $id) {
                                    $isLiked = true;
                                }
                            }

                            if (!$isLiked) {
                                $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                                if ($generativeAsset->getLikes() == 0) {
                                    $generativeAsset->setLikes(1);
                                    $this->entityManager->persist($generativeAsset);
                                    $this->entityManager->flush();
                                }
                                // check if the image is already liked by the user
                                $isImageLiked = $this->entityManager->getRepository(UserLikeImage::class)->findOneBy(['user' => $user, 'generativeAssets' => $generativeAsset]);
                                if (!$isImageLiked) {
                                    $userLikeImage = new UserLikeImage();
                                    $userLikeImage->setUser($user);
                                    $userLikeImage->setImg($generativeAsset);
                                    $userLikeImage->setLikedAt($dateNow);
                                    $this->entityManager->persist($userLikeImage);
                                    $this->entityManager->flush();
                                }
                            }
                        }
                    } else {
                        return [
                            "success" => false,
                            "message" => "not_connected",
                        ];
                    }
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "is_image_liked_by_user" => function () {
                try {
                    $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;
                    if (!empty($_SESSION['id'])) {
                        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                        $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                        $isImageLiked = $this->entityManager->getRepository(UserLikeImage::class)->findOneBy(['user' => $user, 'generativeAssets' => $generativeAsset]);
                        $liked = false;
                        if ($isImageLiked) {
                            $liked = true;
                        }
                        return [
                            "success" => true,
                            "isLiked" => $liked,
                        ];
                    } else {
                        return [
                            "success" => false,
                            "message" => "not_connected",
                        ];
                    }
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_list_of_my_favorite_generative_assets_per_page" => function () {
                try {
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    $page = array_key_exists('page', $_POST) ? htmlspecialchars($_POST['page']) : 1;
                    $limit = 20;
                    $filter = array_key_exists('filter', $_POST) ? htmlspecialchars($_POST['filter']) : null;

                    $assetsUrls = $this->getMyFavoriteGenerativeAssetsByFilters($filter, $page, $limit, $user);
                    $countAssets = $this->entityManager->getRepository(UserLikeImage::class)->getCountOfMyFavoriteSince($user, null);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                        "length" => $countAssets
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_list_of_non_reviewed_generative_assets" => function () {
                // get fetch data 
                $content = file_get_contents("php://input");
                $content = json_decode($content, true);
                $page = array_key_exists('page', $content) ? htmlspecialchars($content['page']) : null;
                $limit = 20;
                $offset = ($page - 1) * $limit;
                try {
                    $generativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findBy(['adminReview' => false], ['createdAt' => 'DESC'], $limit, $offset);
                    $assetsUrls = $this->manageGenerativeAssets($generativeAssets, true);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_total_page_of_non_reviewed_generative_assets" => function () {
                try {
                    $generativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getCountOfNonReviewedAssets();
                    return [
                        "success" => true,
                        "totalPages" => $generativeAssets,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_list_of_all_generative_assets" => function () {
                $content = file_get_contents("php://input");
                $content = json_decode($content, true);
                $page = array_key_exists('page', $content) ? htmlspecialchars($content['page']) : null;
                $isPublic = array_key_exists('isPublic', $content) ? htmlspecialchars($content['isPublic']) : false;
                $limit = 20;
                $offset = ($page - 1) * $limit;
                $boolIsPublic = $isPublic == 1 ? true : false;

                try {
                    $generativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findBy(['isPublic' => $boolIsPublic], ['createdAt' => 'DESC'], $limit, $offset);
                    $assetsUrls = $this->manageGenerativeAssets($generativeAssets, true);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_generative_assets_length" => function () {
                $filter = array_key_exists('filter', $_POST) ? htmlspecialchars($_POST['filter']) : null;
                try {
                    $repository = $this->entityManager->getRepository(GenerativeAssets::class);
                    $count = $this->getCountGenerativeAssetsByFilters($filter, $repository, false, false, null);
                    return [
                        "success" => true,
                        "length" => $count
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_my_assets_length" => function () {
                $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                $filter = array_key_exists('filter', $_POST) ? htmlspecialchars($_POST['filter']) : null;
                try {
                    $repository = $this->entityManager->getRepository(GenerativeAssets::class);
                    $count = $this->getCountGenerativeAssetsByFilters($filter, $repository, true, $user, null);
                    return [
                        "success" => true,
                        "length" => $count
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "update_validation_for_generative_asset" => function () {
                $Autorisation = $this->entityManager->getRepository(Regular::class)->findOneBy(['user' => htmlspecialchars($_SESSION['id'])]);
                if ($Autorisation->getIsAdmin() == 0) {
                    return [
                        "success" => false,
                        "message" => "not_allowed",
                    ];
                }
                $content = file_get_contents("php://input");
                $content = json_decode($content, true);
                $id = array_key_exists('id', $content) ? htmlspecialchars($content['id']) : null;
                $isPublic = array_key_exists('is_public', $content) ? htmlspecialchars($content['is_public']) : false;
                $is_validated = array_key_exists('is_validated', $content) ? htmlspecialchars($content['is_validated']) : null;
                $boolIsValidated = $is_validated == 1 ? true : false;
                $boolIsPublic = $isPublic == 1 ? true : false;

                try {
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                    $generativeAsset->setAdminReview($boolIsValidated);
                    $generativeAsset->setIsPublic($boolIsPublic);
                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->flush();
                    return [
                        "success" => true,
                        "message" => "updated",
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_reviewed_generative_assets_length" => function () {
                $content = file_get_contents("php://input");
                $content = json_decode($content, true);
                $isPublic = array_key_exists('is_public', $content) ? htmlspecialchars($content['is_public']) : false;
                $boolIsPublic = $isPublic == 1 ? true : false;
                try {
                    $countGenerativeAssetsNotPublicReviewed = $this->entityManager->getRepository(GenerativeAssets::class)->getCountOfNonReviewedAssetsNotPublic($boolIsPublic);
                    return [
                        "success" => true,
                        "length" => $countGenerativeAssetsNotPublicReviewed
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_public_generative_assets_by_id" => function () {
                try {
                    $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;
                    $asset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                    if (!$asset || !$this->canSeeGenerativeAsset($asset)) {
                        return ["success" => false, "message" => "not_found"];
                    }
                    $creator = [];
                    if ($asset->getUser() != null) {
                        $creator['id'] = $asset->getUser()->getId();
                        $creator['firstname'] = $asset->getUser()->getFirstName();
                        $creator['surname'] = $asset->getUser()->getSurname();
                        $creator['picture'] = $asset->getUser()->getPicture();
                    } else {
                        $creator['id'] = null;
                        $creator['firstname'] = "Anonymous";
                        $creator['surname'] = "Anonymous";
                    }
                    return [
                        "success" => true,
                        "assets" => [
                            "id" => $asset->getId(),
                            "url" => $this->bucketGenerativeAssetsEndpoint . $asset->getName(),
                            "likes" => $asset->getLikes(),
                            "createdAt" => $asset->getCreatedAt()->format('Y-m-d H:i:s'),
                            "prompt" => $asset->getPrompt(),
                            "negativePrompt" => $asset->getNegativePrompt(),
                            "width" => (int)$asset->getWidth(),
                            "height" => (int)$asset->getHeight(),
                            "cfgScale" => $asset->getCfgScale(),
                            "modelName" => $asset->getModelName(),
                            "creator" => $creator,
                        ]
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_public_generative_assets_by_ids" => function () {
                try {
                    $ids = array_key_exists('ids', $_POST) ? $_POST['ids'] : null;
                    $asset = $this->entityManager->getRepository(GenerativeAssets::class)->findByArrayOfIds($ids);
                    $assets = [];
                    foreach ($asset as $a) {
                        if (!$this->canSeeGenerativeAsset($a)) {
                            continue;
                        }
                        $creator = [];
                        if ($a->getUser() != null) {
                            $creator['id'] = $a->getUser()->getId();
                            $creator['firstname'] = $a->getUser()->getFirstName();
                            $creator['surname'] = $a->getUser()->getSurname();
                            $creator['picture'] = $a->getUser()->getPicture();
                        } else {
                            $creator['id'] = null;
                            $creator['firstname'] = "Anonymous";
                            $creator['surname'] = "Anonymous";
                        }
                        $assets[] = [
                            "id" => $a->getId(),
                            "url" => $this->bucketGenerativeAssetsEndpoint . $a->getName(),
                            "likes" => $a->getLikes(),
                            "createdAt" => $a->getCreatedAt()->format('Y-m-d H:i:s'),
                            "prompt" => $a->getPrompt(),
                            "negativePrompt" => $a->getNegativePrompt(),
                            "width" => (int)$a->getWidth(),
                            "height" => (int)$a->getHeight(),
                            "cfgScale" => $a->getCfgScale(),
                            "modelName" => $a->getModelName(),
                            "creator" => $creator,
                        ];
                    }
                    return [
                        "success" => true,
                        "assets" => $assets,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
              "check_duplicate_generative_assets" => function () {
                $prompt = array_key_exists('prompt', $_POST) ? $_POST['prompt'] : null;
                $negativePrompt = array_key_exists('negativePrompt', $_POST) ? $_POST['negativePrompt'] : null;
                $width = array_key_exists('width', $_POST) ? htmlspecialchars($_POST['width']) : null;
                $height = array_key_exists('height', $_POST) ? htmlspecialchars($_POST['height']) : null;
                $scale = array_key_exists('cfgScale', $_POST) ? htmlspecialchars($_POST['cfgScale']) : null;
                $modelName = array_key_exists('modelLink', $_POST) ? htmlspecialchars($_POST['modelLink']) : null;
                if ($scale === "") {
                    $scale = null;
                }

                if (!$prompt || !$width || !$height || !$modelName) {
                    return [
                        "success" => false,
                        "message" => "missing_data",
                        "missingData" => [
                            "prompt" => $prompt,
                            "width" => $width,
                            "height" => $height,
                            "modelName" => $modelName,
                        ]
                    ];
                }
                try {
                    $assets = $this->findGenerativeAssetDuplicates($prompt, $negativePrompt, $width, $height, $scale, $modelName);
                    $isDuplicate = !empty($assets) ? $assets[0] : null;
                    
                    if ($_SESSION && array_key_exists('id', $_SESSION) && $isDuplicate) {
                        $generatedUUID = $this->generateUUIDv4();
                        $_SESSION["assets_to_duplicate"] = [
                            "uuid" => $generatedUUID,
                            "id" => $isDuplicate->getId(),
                        ];

                        return [
                            "success" => true,
                            "isDuplicate" => true,
                            "data" => ["creationSteps" => $isDuplicate->getCreationSteps()],
                            "uuid" => $generatedUUID,
                            "logged" => true,
                        ];
                    }

                    if ($isDuplicate) {
                        return [
                            "success" => true,
                            "isDuplicate" => true,
                            "data" => ["creationSteps" => $isDuplicate->getCreationSteps()],
                            "logged" => false,
                        ];
                    } else {
                        return [
                            "success" => true,
                            "isDuplicate" => false,
                            "assetsChecked" => count($assets),
                        ];
                    }

                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "validate_duplicate_asset" => function () {
                $uuid = array_key_exists('uuid', $_POST) ? htmlspecialchars($_POST['uuid']) : null;
                $score = array_key_exists('score', $_POST) ? htmlspecialchars($_POST['score']) : null;
                if (!$uuid) {
                    return [
                        "success" => false,
                        "message" => "missing_data",
                    ];
                }

                if (!$_SESSION || !array_key_exists('id', $_SESSION)) {
                    return [
                        "success" => false,
                        "message" => "not_connected",
                    ];
                }

                if (!$_SESSION || !array_key_exists('assets_to_duplicate', $_SESSION)) {
                    return [
                        "success" => false,
                        "message" => "no_duplicate",
                    ];
                }

                if ($_SESSION['assets_to_duplicate']['uuid'] != $uuid) {
                    return [
                        "success" => false,
                        "message" => "wrong_uuid",
                    ];
                }

                $isDuplicate = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $_SESSION['assets_to_duplicate']['id']]);

                $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                $newAssets = new GenerativeAssets();
                $newAssets->setPrompt($isDuplicate->getPrompt());
                $newAssets->setName($isDuplicate->getName());
                $newAssets->setNegativePrompt($isDuplicate->getNegativePrompt());
                $newAssets->setWidth($isDuplicate->getWidth());
                $newAssets->setHeight($isDuplicate->getHeight());
                if ($isDuplicate->getCfgScale() !== null) {
                    $newAssets->setCfgScale($isDuplicate->getCfgScale());
                }
                $newAssets->setModelName($isDuplicate->getModelName());
                $newAssets->setUser($user);
                $newAssets->setCreatedAt(new \DateTime('now', new \DateTimeZone('Europe/Paris')));
                $newAssets->setIsPublic(false);
                $newAssets->setLikes(0);
                $newAssets->setAdminReview(false);
                $newAssets->setLang($_COOKIE['lang'] ?? 'en');
                $newAssets->setCreationSteps($isDuplicate->getCreationSteps());
                $newAssets->setScore($score);
                $this->entityManager->persist($newAssets);
                $this->entityManager->flush();

                unset($_SESSION['assets_to_duplicate']);

                return [
                    "success" => true,
                    "message" => "duplicated",
                    "id" => $newAssets->getId(),

                ];
            },
            "get_concours_generative_assets_per_page" => function () {
                try {
                    //$page = array_key_exists('page', $_POST) ? htmlspecialchars($_POST['page']) : null;
                    $limit = 20;
                    //$offset = ($page - 1) * $limit;
                    $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getAllAssetsWithPrefix('concours-educatech');
                    $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_competition_assets_by_key" => function () {
                try {
                    $key = array_key_exists('key', $_POST) ? htmlspecialchars($_POST['key']) : null;
                    $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getAllAssetsWithPrefix($key);
                    $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_my_competition_assets_by_key" => function () {
                try {
                    $key = array_key_exists('key', $_POST) ? htmlspecialchars($_POST['key']) : null;
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getUserAssetsWithPrefix($key, $user);
                    $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "toggle_generative_asset_visibility" => function () {
                $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;

                try {
                    if (empty($_SESSION['id'])) {
                        return ["success" => false, "message" => "not_authenticated"];
                    }

                    $restrictions = UtilsTrait::getUserRestrictions($this->entityManager);
                    if (empty($restrictions['premium']) || $restrictions['premium'] !== true) {
                        return ["success" => false, "message" => "not_premium"];
                    }

                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id, 'user' => $user]);

                    if (!$generativeAsset) {
                        return ["success" => false, "message" => "not_found"];
                    }

                    $newVisibility = !$generativeAsset->getIsPublic();
                    if ($newVisibility) {
                        $pendingReport = $this->entityManager->getRepository(GenerativeAssetsReport::class)->findOneBy(['generativeAsset' => $generativeAsset, 'resolvedAt' => null]);
                        if ($pendingReport) {
                            return ["success" => false, "message" => "under_review"];
                        }
                    }
                    $generativeAsset->setIsPublic($newVisibility);

                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->flush();

                    return [
                        "success" => true,
                        "isPublic" => $newVisibility,
                    ];
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "set_private_generative_asset" => function () {
                $id = array_key_exists('id', $_POST) ? htmlspecialchars($_POST['id']) : null;

                try {
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id, 'user' => $user]);

                    if (!$generativeAsset) {
                        return [
                            "success" => false,
                            "message" => "not_found",
                        ];
                    }

                    $generativeAsset->setAdminReview(true);
                    $generativeAsset->setIsPublic(false);
                    $generativeAsset->setLikes(0);
                    $generativeAsset->setUser(null);

                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->flush();
                    return [
                        "success" => true,
                        "message" => "updated",
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "delete_generative_asset" => function () {
                $id = array_key_exists('id', $_POST) ? intval($_POST['id']) : 0;

                try {
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id, 'user' => $user]);

                    if (!$user || !$generativeAsset) {
                        return ["success" => false, "message" => "not_found"];
                    }

                    return $this->removeGenerativeAssetWithFiles($generativeAsset);
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "report_generative_asset" => function () {
                $id = array_key_exists('id', $_POST) ? intval($_POST['id']) : 0;
                $reason = array_key_exists('reason', $_POST) ? trim((string) $_POST['reason']) : '';

                try {
                    $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $_SESSION['id']]);
                    if (!$user) {
                        return ["success" => false, "message" => "not_connected"];
                    }

                    $reasonLength = mb_strlen($reason);
                    if ($reasonLength < 5 || $reasonLength > 500) {
                        return ["success" => false, "message" => "invalid_reason"];
                    }

                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id, 'isPublic' => true]);
                    if (!$generativeAsset) {
                        return ["success" => false, "message" => "not_found"];
                    }

                    $reportRepository = $this->entityManager->getRepository(GenerativeAssetsReport::class);
                    if ($reportRepository->findOneBy(['generativeAsset' => $generativeAsset, 'user' => $user])) {
                        return ["success" => false, "message" => "already_reported"];
                    }

                    $now = new \DateTime('now', new \DateTimeZone('Europe/Paris'));
                    $recentReports = (int) $reportRepository->createQueryBuilder('r')
                        ->select('COUNT(r.id)')
                        ->where('r.user = :user')
                        ->andWhere('r.createdAt > :since')
                        ->setParameter('user', $user)
                        ->setParameter('since', (clone $now)->modify('-1 hour'))
                        ->getQuery()
                        ->getSingleScalarResult();
                    if ($recentReports >= self::REPORTS_PER_HOUR) {
                        return ["success" => false, "message" => "rate_limited"];
                    }

                    $report = new GenerativeAssetsReport();
                    $report->setGenerativeAsset($generativeAsset);
                    $report->setUser($user);
                    $report->setReason($reason);
                    $report->setCreatedAt($now);
                    // Hidden right away, pending moderation.
                    $generativeAsset->setIsPublic(false);

                    $this->entityManager->persist($report);
                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->flush();

                    return ["success" => true, "message" => "reported"];
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "get_pending_generative_asset_reports" => function () {
                $page = max(1, intval($_POST['page'] ?? 1));
                $limit = 20;

                try {
                    $reportRepository = $this->entityManager->getRepository(GenerativeAssetsReport::class);
                    $rows = $reportRepository->createQueryBuilder('r')
                        ->select('IDENTITY(r.generativeAsset) AS assetId, MAX(r.createdAt) AS lastReportAt, COUNT(r.id) AS reportCount')
                        ->where('r.resolvedAt IS NULL')
                        ->groupBy('r.generativeAsset')
                        ->orderBy('lastReportAt', 'DESC')
                        ->setFirstResult(($page - 1) * $limit)
                        ->setMaxResults($limit)
                        ->getQuery()
                        ->getArrayResult();
                    $total = $this->countPendingReportedAssets();

                    $ids = array_map('intval', array_column($rows, 'assetId'));
                    $assetsById = [];
                    $reportsByAsset = [];
                    if (!empty($ids)) {
                        foreach ($this->entityManager->getRepository(GenerativeAssets::class)->findBy(['id' => $ids]) as $asset) {
                            $assetsById[$asset->getId()] = $asset;
                        }
                        foreach ($reportRepository->findBy(['generativeAsset' => $ids, 'resolvedAt' => null], ['createdAt' => 'DESC']) as $report) {
                            $reporter = $report->getUser();
                            $reportsByAsset[$report->getGenerativeAsset()->getId()][] = [
                                "reason" => $report->getReason(),
                                "createdAt" => $report->getCreatedAt()->format('Y-m-d H:i:s'),
                                "reporter" => [
                                    "id" => $reporter->getId(),
                                    "firstname" => $reporter->getFirstName(),
                                    "surname" => $reporter->getSurname(),
                                ],
                            ];
                        }
                    }

                    $items = [];
                    foreach ($ids as $assetId) {
                        if (!isset($assetsById[$assetId])) {
                            continue;
                        }
                        $asset = $assetsById[$assetId];
                        $owner = $asset->getUser();
                        $items[] = [
                            "id" => $asset->getId(),
                            "url" => $this->bucketGenerativeAssetsEndpoint . $asset->getName(),
                            "prompt" => $asset->getPrompt(),
                            "createdAt" => $asset->getCreatedAt()->format('Y-m-d H:i:s'),
                            "isPublic" => $asset->getIsPublic(),
                            "creator" => $owner ? [
                                "id" => $owner->getId(),
                                "firstname" => $owner->getFirstName(),
                                "surname" => $owner->getSurname(),
                            ] : null,
                            "reports" => $reportsByAsset[$assetId] ?? [],
                        ];
                    }

                    return [
                        "success" => true,
                        "items" => $items,
                        "total" => $total,
                        "pages" => (int) ceil($total / $limit),
                    ];
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "count_pending_generative_asset_reports" => function () {
                try {
                    return ["success" => true, "count" => $this->countPendingReportedAssets()];
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "restore_reported_generative_asset" => function () {
                $id = array_key_exists('id', $_POST) ? intval($_POST['id']) : 0;

                try {
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                    if (!$generativeAsset) {
                        return ["success" => false, "message" => "not_found"];
                    }

                    // Marked as reviewed too, so it does not come back in the legacy review queue.
                    $generativeAsset->setIsPublic(true);
                    $generativeAsset->setAdminReview(true);
                    $this->entityManager->persist($generativeAsset);
                    $this->entityManager->createQueryBuilder()
                        ->update(GenerativeAssetsReport::class, 'r')
                        ->set('r.resolvedAt', ':now')
                        ->where('r.generativeAsset = :asset')
                        ->andWhere('r.resolvedAt IS NULL')
                        ->setParameter('now', new \DateTime('now', new \DateTimeZone('Europe/Paris')))
                        ->setParameter('asset', $generativeAsset)
                        ->getQuery()
                        ->execute();
                    $this->entityManager->flush();

                    return ["success" => true, "message" => "restored"];
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "delete_reported_generative_asset" => function () {
                $id = array_key_exists('id', $_POST) ? intval($_POST['id']) : 0;

                try {
                    $generativeAsset = $this->entityManager->getRepository(GenerativeAssets::class)->findOneBy(['id' => $id]);
                    if (!$generativeAsset) {
                        return ["success" => false, "message" => "not_found"];
                    }

                    return $this->removeGenerativeAssetWithFiles($generativeAsset);
                } catch (Exception $e) {
                    return ["success" => false, "message" => $e->getMessage()];
                }
            },
            "get_all_competition" => function () {
                try {
                    $competition = $this->entityManager->getRepository(Competitions::class)->getAllCompetitions();

                    return [
                        "success" => true,
                        "assets" => $competition,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_all_games" => function () {
                try {
                    $games = $this->entityManager->getRepository(Games::class)->getAllGames();

                    return [
                        "success" => true,
                        "assets" => $games,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_current_game" => function () {
                try {
                    $games = $this->entityManager->getRepository(Games::class)->getCurrentGame();

                    return [
                        "success" => true,
                        "assets" => $games,
                    ];
                } catch (Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
            "get_total_count_of_anormal_assets" => function () {
                try {
                    $count = $this->entityManager
                        ->getRepository(GenerativeAssets::class)
                        ->getCountOfAnormalAssets();
                    $response = new \stdClass();
                    $response->success = true;
                    $response->count = $count;
                    $response->toto = "toto";
                    return $response;
                } catch (\Exception $e) {
                    $response = new \stdClass();
                    $response->success = false;
                    $response->message = $e->getMessage();
                    return $response;
                }
            },
            "get_list_of_anormal_assets" => function () {
                $content = file_get_contents("php://input");
                $content = json_decode($content, true);
                $page = isset($content['page']) ? htmlspecialchars($content['page']) : 1;
                $limit = 20;
                $offset = ($page - 1) * $limit;
                try {
                    $generativeAssets = $this->entityManager
                        ->getRepository(GenerativeAssets::class)
                        ->getAnormalAssets($limit, $offset);

                    $assetsUrls = $this->manageGenerativeAssets($generativeAssets, true);
                    return [
                        "success" => true,
                        "assets" => $assetsUrls,
                    ];
                } catch (\Exception $e) {
                    $response = new \stdClass();
                    $response->success = false;
                    $response->message = $e->getMessage();
                    return $response;
                }
            },
            "get-audio-tts" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $request = !empty($_POST['data']) ? $_POST['data'] : null;
                    $key = array_key_exists('key', $request) ? $request['key'] : null;
                    $folder = array_key_exists('folderId', $request) ? $request['folderId'] : null;

                    if (!$key) {
                        return [
                            "success" => false,
                            "message" => "no_key_provided",
                        ];
                    }

                    if (!$folder) {
                        return [
                            "success" => false,
                            "message" => "no_folder_id_provided",
                        ];
                    }

                    $finalDestinationKey = $folder.'/'.$key.'.opus';
                    $cmd = $this->clientS3->getCommand('GetObject', [
                        'Bucket' => $this->ttsBucket,
                        'Key' => $finalDestinationKey,
                    ]);
                    $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');
                
                    return [
                        "success" => true,
                        "downloadUrl" => (string) $request->getUri(),
                        "key" => $key,
                        "folderId" => $folder,
                    ];
                } else {
                    return [
                        "success" => false,
                        "error" => "method_not_allowed",
                    ];
                }
            },
            "put-audio-tts" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $request = !empty($_POST['data']) ? $_POST['data'] : null;
                    $key = array_key_exists('key', $request) ? $request['key'] : null;
                    $userId = !empty($_SESSION['id']) ? $_SESSION['id'] : null;
                    if (!$key) {
                        $key = md5(uniqid(rand(), true));
                    }
                    
                    $folder = hash_hmac('sha256', $userId, $this->ttsSecretKey);

                    if ($key && $folder) {
                        $finalDestinationKey = $folder.'/'.$key.'.opus';
                        $cmd = $this->clientS3->getCommand('PutObject', [
                            'Bucket' => $this->ttsBucket,
                            'Key' => $finalDestinationKey,
                            'ContentType' => 'audio/opus',
                        ]);
                        $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');
                
                        return [
                            "success" => true,
                            "uploadUrl" => (string) $request->getUri(),
                            "key" => $key,
                            "folderId" => $folder,
                        ];
                    } else {
                        return [
                            "success" => false,
                            "message" => "missing_data",
                        ];
                    }


                } else {
                    return [
                        "success" => false,
                        "error" => "method_not_allowed",
                    ];
                }
            },
            "update-audio-tts" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $request = !empty($_POST['data']) ? $_POST['data'] : null;
                    $key = array_key_exists('key', $request) ? $request['key'] : null;
                    $folder = array_key_exists('folderId', $request) ? $request['folderId'] : null;

                    if (!$key) {
                        return [
                            "success" => false,
                            "message" => "no_key_provided",
                        ];
                    }

                    if (!$folder) {
                        return [
                            "success" => false,
                            "message" => "no_folder_id_provided",
                        ];
                    }

                    $finalDestinationKey = $folder.'/'.$key.'.opus';
                    $cmd = $this->clientS3->getCommand('PutObject', [
                        'Bucket' => $this->ttsBucket,
                        'Key' => $finalDestinationKey,
                        'ContentType' => 'audio/opus',
                    ]);
                    $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');
            
                    return [
                        "success" => true,
                        "uploadUrl" => (string) $request->getUri(),
                        "key" => $key,
                        "folderId" => $folder,
                    ];

                } else {
                    return [
                        "success" => false,
                        "error" => "method_not_allowed",
                    ];
                }
            },
            "delete-audio-tts" => function () {
                if ($_SERVER['REQUEST_METHOD'] == "POST") {
                    $request = !empty($_POST['data']) ? $_POST['data'] : null;
                    $key = array_key_exists('key', $request) ? $request['key'] : null;
                    $folder = array_key_exists('folderId', $request) ? $request['folderId'] : null;

                    if (!$key) {
                        return [
                            "success" => false,
                            "message" => "no_key_provided",
                        ];
                    }

                    if (!$folder) {
                        return [
                            "success" => false,
                            "message" => "no_project_id_provided",
                        ];
                    }

                    $finalDestinationKey = $folder.'/'.$key.'.opus';

                    try {
                        $this->clientS3->deleteObject([
                            'Bucket' => $this->ttsBucket,
                            'Key'    => $finalDestinationKey,
                        ]);

                        return [
                            "success" => true,
                            "message" => "deleted",
                        ];
                    } catch (\Exception $e) {
                        return [
                            "success" => false,
                            "message" => $e->getMessage(),
                        ];
                    }
                } else {
                    return [
                        "success" => false,
                        "error" => "method_not_allowed",
                    ];
                }
            },
            "admin-delete-from-scaleway" => function () {
                $Autorisation = $this->entityManager->getRepository(Regular::class)->findOneBy(['user' => htmlspecialchars($_SESSION['id'])]);
                if ($Autorisation->getIsAdmin() == 0) {
                    return [
                        "success" => false,
                        "message" => "not_allowed",
                    ];
                }


                $request = !empty($_POST['data']) ? $_POST['data'] : null;
                $projectLink = array_key_exists('projectLink', $request) ? $request['projectLink'] : null;
                $userId = array_key_exists('userId', $request) ? $request['userId'] : null;

                $imageFromUserId = null;
                if ($projectLink) {
                    $project = $this->entityManager->getRepository(Project::class)->findOneBy(['link' => $projectLink]);
                    if ($project) {
                        $imageFromUserId = $project->getUser();
                    } else {
                        return [
                            "success" => false,
                            "message" => "project_not_found",
                        ];
                    }
                }

                if ($userId) {
                    $userExists = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $userId]);
                    if (!$userExists) {
                        return [
                            "success" => false,
                            "message" => "user_not_found",
                        ];
                    } else {
                        $imageFromUserId = $userExists;
                    }
                }

                $userAssets = $this->entityManager->getRepository(UserAssets::class)->findBy(['user' => $imageFromUserId]);
                if (!$userAssets) {
                    return [
                        "success" => false,
                        "message" => "no_assets_found",
                    ];
                }

                $assetsLinks = [];
                try {
                    foreach ($userAssets as $asset) {
                        $assetsLinks[] = $asset->getLink();
                        $this->clientS3->deleteObject([
                            'Bucket' => $this->bucket,
                            'Key'    => $asset->getLink(),
                        ]);
                        $this->entityManager->remove($asset);
                    }

                    if (!empty($assetsLinks)) {
                        $this->deleteMultipleAssetsS3($assetsLinks, $this->bucket);
                    }

                    return [
                        "success" => true,
                        "message" => "deleted",
                    ];
                } catch (\Exception $e) {
                    return [
                        "success" => false,
                        "message" => $e->getMessage(),
                    ];
                }
            },
        );

        if (!isset($this->actions[$action])) {
            return ["success" => false, "message" => "unknown_action"];
        }

        $accessError = $this->checkActionAccess($action);
        if ($accessError !== null) {
            return $accessError;
        }

        return call_user_func($this->actions[$action], $data);
    }

    private function checkActionAccess(string $action): ?array
    {
        if (in_array($action, self::PUBLIC_ACTIONS, true)) {
            return null;
        }

        if (in_array($action, self::NODE_ACTIONS, true)) {
            $secret = $_POST['secret'] ?? null;
            if (!is_string($secret) || empty($_ENV['VS_NODE_SECRET']) || !hash_equals($_ENV['VS_NODE_SECRET'], $secret)) {
                http_response_code(403);
                return ["success" => false, "message" => "forbidden"];
            }
            return null;
        }

        if (empty($_SESSION['id'])) {
            return ["success" => false, "message" => "not_connected"];
        }

        if (in_array($action, self::ADMIN_ACTIONS, true)) {
            $regular = $this->entityManager->getRepository(Regular::class)->findOneBy(['user' => $_SESSION['id']]);
            if (!$regular || !$regular->getIsAdmin()) {
                return ["success" => false, "message" => "not_allowed"];
            }
        }

        return null;
    }


    function getGenerativeAssetsByFilters($filter = null, $page = 1, $limit = 20, $repository)
    {
        $offset = ($page - 1) * $limit;

        $publicGenerativeAssets = null;
        switch ($filter) {
            case 'most-popular-today':
                $publicGenerativeAssets = $repository->getAllMostPopularByCreatedAt($this->today, $limit, $offset);
                break;
            case 'most-recent':
                $publicGenerativeAssets = $repository->findBy(['isPublic' => true], ['createdAt' => 'DESC'], $limit, $offset);
                break;
            case 'most-popular':
                $publicGenerativeAssets = $repository->findBy(['isPublic' => true], ['likes' => 'DESC'], $limit, $offset);
                break;
            case 'most-popular-week':
                $publicGenerativeAssets = $repository->getAllMostPopularByCreatedAt($this->oneWeekAgo, $limit, $offset);
                break;
            case 'most-popular-month':
                $publicGenerativeAssets = $repository->getAllMostPopularByCreatedAt($this->oneMonthAgo, $limit, $offset);
                break;
            default:
                $publicGenerativeAssets = $repository->findBy(['isPublic' => true], ['createdAt' => 'DESC'], $limit, $offset);
                break;
        }

        $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);
        return $assetsUrls;
    }


    function getMyGenerativeAssetsByFilters($filter = null, $page = 1, $limit = 20, $user)
    {
        $offset = ($page - 1) * $limit;
        $publicGenerativeAssets = null;
        switch ($filter) {

            case 'most-recent':
                $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findBy(['user' => $user], ['createdAt' => 'DESC'], $limit, $offset);
                break;
            case 'most-popular':
                $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findBy(['user' => $user], ['likes' => 'DESC'], $limit, $offset);
                break;
            case 'most-popular-week':
                $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getMyMostPopularByCreatedAt($this->oneWeekAgo, $limit, $offset, $user);
                break;
            case 'most-popular-month':
                $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getMyMostPopularByCreatedAt($this->oneMonthAgo, $limit, $offset, $user);
                break;
            case 'most-popular-today':
                $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->getMyMostPopularByCreatedAt($this->today, $limit, $offset, $user);
                break;
            default:
                $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findBy(['user' => $user], ['createdAt' => 'DESC'], $limit, $offset);
                break;
        }

        $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);
        return $assetsUrls;
    }

    /* 
        * Get the count of generative assets by filters
        * @param $filters string
        * @param $page int
        * @param $limit int
        * @param $repository object
        * @param $mine bool
        * @param $user object
    */
    function getCountGenerativeAssetsByFilters($filter = null, $repository, $mine = false, $user = null, $isPublic = true)
    {
        $count = 0;
        switch ($filter) {

            case 'most-recent':
                $count = $repository->getCountAll(false, false, $mine, $user, $isPublic);
                break;
            case 'most-popular':
                $count = $repository->getCountAll(false, true, $mine, $user, $isPublic);
                break;
            case 'most-popular-week':
                $count = $repository->getCountAllMostPopularByCreatedAt($this->oneWeekAgo, $mine, $user, $isPublic);
                break;
            case 'most-popular-month':
                $count = $repository->getCountAllMostPopularByCreatedAt($this->oneMonthAgo, $mine, $user, $isPublic);
                break;
            case 'most-popular-today':
                $count = $repository->getCountAllMostPopularByCreatedAt($this->today,  $mine, $user, $isPublic);
                break;
            default:
                $count = $repository->getCountAll(false, false, $mine, $user, $isPublic);
                break;
        }

        return $count;
    }


    function getMyFavoriteGenerativeAssetsByFilters($filter = null, $page = 1, $limit = 20, $user)
    {
        $offset = ($page - 1) * $limit;
        $repository = $this->entityManager->getRepository(UserLikeImage::class);

        $likedImages = [];

        $assetsIds = $repository->getIdsImagesOfMyFavorite($user);
        $ids = [];
        foreach ($assetsIds as $assetId) {
            $ids[] = $assetId->getImg()->getId();
        }

        if (empty($ids)) {
            return [];
        }

        switch ($filter) {

            case 'most-recent':
                //$likedImages = $this->processReturnFromFavorite($repository->getMyFavoriteSince($user, null, $limit, $offset));
                $likedImages = $this->entityManager->getRepository(GenerativeAssets::class)->getAllMostPopularSinceFromArray($limit, $offset, $ids, null);
                break;
            case 'most-popular':
                $likedImages = $this->entityManager->getRepository(GenerativeAssets::class)->getAllMostPopularFromArray($limit, $offset, $ids);
                break;
            case 'most-popular-week':
                /* $likedImages = $this->processReturnFromFavorite($repository->getMyFavoriteSince($user, $this->oneWeekAgo, $limit, $offset)); */
                $likedImages = $this->entityManager->getRepository(GenerativeAssets::class)->getAllMostPopularSinceFromArray($limit, $offset, $ids, $this->oneWeekAgo);
                break;
            case 'most-popular-month':
                /* $likedImages = $this->processReturnFromFavorite($repository->getMyFavoriteSince($user, $this->oneMonthAgo, $limit, $offset)); */
                $likedImages = $this->entityManager->getRepository(GenerativeAssets::class)->getAllMostPopularSinceFromArray($limit, $offset, $ids, $this->oneMonthAgo);
                break;
            case 'most-popular-today':
                $likedImages = $this->entityManager->getRepository(GenerativeAssets::class)->getAllMostPopularSinceFromArray($limit, $offset, $ids, $this->today);
                break;
            default:
                $likedImages = $this->entityManager->getRepository(GenerativeAssets::class)->getAllMostPopularSinceFromArray($limit, $offset, $ids, null);
                break;
        }

        $assetsUrls = $this->manageGenerativeAssets($likedImages, true);
        return $assetsUrls;
    }

    function processReturnFromFavorite($array = null)
    {
        $likedImages = [];
        foreach ($array as $asset) {
            $likedImages[] = $asset->getImg();
        }
        return $likedImages;
    }

    public function getBestAssetsOfThisWeek($start, $end, int $limit = 10, int $offset = 0)
    {
        // Calculer la date de début et de fin de la semaine cible
        $startOfWeek = new \DateTime($start);
        $startOfWeek->setTime(0, 0, 0);
        $endOfWeek = new \DateTime($end);
        $endOfWeek->setTime(23, 59, 59);
        $publicGenerativeAssets = [];

        $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findAssetsByWeek($startOfWeek, $endOfWeek, true, $limit, $offset);
        $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);
        return $assetsUrls;
    }

    public function getAssetsOfGame($start, $end, int $limit = 10, int $offset = 0)
    {
        // Calculer la date de début et de fin de la semaine cible
        $startOfWeek = new \DateTime($start);
        $startOfWeek->setTime(0, 0, 0);
        $endOfWeek = new \DateTime($end);
        $endOfWeek->setTime(23, 59, 59);
        $publicGenerativeAssets = [];

        $publicGenerativeAssets = $this->entityManager->getRepository(GenerativeAssets::class)->findAssetsByGame($startOfWeek, $endOfWeek, true, $limit, $offset);
        $assetsUrls = $this->manageGenerativeAssets($publicGenerativeAssets, true);


        return $assetsUrls;
    }

    function getGenerativeAssetsFromScaleway(string $key)
    {
        // get all linked image with the user who start by the key
        $existingImagesFromS3 = $this->listObjectsFromBucket($this->bucketGenerativeAssets, $key);

        if ($existingImagesFromS3 && !empty($existingImagesFromS3['Contents'])) {
            foreach ($existingImagesFromS3['Contents'] as $image) {
                $imagesToGet[] = $this->bucketGenerativeAssetsEndpoint . '/' . $image['Key'];
            }
        }
        return $imagesToGet;
    }

    function manageGenerativeAssets(array $generativeAssets = [], bool $includeMine = false)
    {
        $assetsUrls = [];
        foreach ($generativeAssets as $asset) {
            if (is_object($asset)) {
                if ($asset->getIsPublic() === false && $includeMine === false) {
                    continue;
                }
                $creator = [];
                if ($asset->getUser() !== null) {
                    $creator['id'] = $asset->getUser()->getId();
                    $creator['firstname'] = $asset->getUser()->getFirstName();
                    $creator['surname'] = $asset->getUser()->getSurname();
                    $creator['picture'] = $asset->getUser()->getPicture();
                } else {
                    $creator['id'] = null;
                    $creator['firstname'] = "Anonymous";
                    $creator['surname'] = "Anonymous";
                    $creator['picture'] = "";
                }
                $assetsUrls[] = [
                    "id"            => $asset->getId(),
                    "url"           => $this->bucketGenerativeAssetsEndpoint . $asset->getName(),
                    "likes"         => $asset->getLikes(),
                    "createdAt"     => $asset->getCreatedAt()->format('Y-m-d H:i:s'),
                    "prompt"        => $asset->getPrompt(),
                    "negativePrompt" => $asset->getNegativePrompt(),
                    "width"         => (int)$asset->getWidth(),
                    "height"        => (int)$asset->getHeight(),
                    "cfgScale"      => $asset->getCfgScale(),
                    "modelName"     => $asset->getModelName(),
                    "creator"       => $creator,
                    "creationSteps" => $asset->getCreationSteps(),
                    "score"        => $asset->getScore(),
                    "isPublic"      => $asset->getIsPublic(),
                ];
            } elseif (is_array($asset)) {
                if (isset($asset['is_public']) && $asset['is_public'] == 0 && $includeMine === false) {
                    continue;
                }
                $creator = [];
                if (!empty($asset['user_id'])) {
                    $creator['id'] = $asset['user_id'];
                    $creator['firstname'] = ""; // ou une valeur par défaut
                    $creator['surname'] = "";
                    $creator['picture'] = "";
                } else {
                    $creator['id'] = null;
                    $creator['firstname'] = "Anonymous";
                    $creator['surname'] = "Anonymous";
                    $creator['picture'] = "";
                }
                $assetsUrls[] = [
                    "id"            => $asset['id'],
                    "url"           => $this->bucketGenerativeAssetsEndpoint . $asset['name'],
                    "likes"         => $asset['likes'],
                    "createdAt"     => $asset['created_at'],
                    "prompt"        => $asset['prompt'],
                    "negativePrompt" => $asset['negative_prompt'],
                    "width"         => (int)$asset['witdh'],
                    "height"        => (int)$asset['height'],
                    "cfgScale"      => $asset['cfg_scale'],
                    "modelName"     => $asset['model_name'],
                    "creator"       => $creator,
                    "creationSteps" => $asset['creation_steps'],
                    "score"        => $asset['score'],
                    "isPublic"      => isset($asset['is_public']) ? (bool)$asset['is_public'] : null,
                ];
            }
        }
        return $assetsUrls;
    }

    private function checkKeyAndUser($key, $user)
    {
        if (!$user) {
            return [
                "success" => false,
                "message" => "User not found",
            ];
        }

        if (!$key) {
            return [
                "success" => false,
                "message" => "No key provided",
            ];
        }

        return [
            "success" => true
        ];
    }

    private function linkAssetToUser(String $userId, String $link, Bool $isPublic)
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $userId]);
        $test = new UserAssets();
        $test->setUser($user);
        $test->setLink($link);
        $test->setIsPublic($isPublic);
        $this->entityManager->persist($test);
        $this->entityManager->flush();
    }

    private function deleteUserLinkAsset(String $userId, String $link)
    {
        $test = $this->entityManager->getRepository(UserAssets::class)->findOneBy(['user' => $userId, 'link' => $link]);
        $this->entityManager->remove($test);
        $this->entityManager->flush();
    }

    private function isUserLinkedToAsset(String $userId, String $link): bool
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['id' => $userId]);
        $test = $this->entityManager->getRepository(UserAssets::class)->findOneBy(['user' => $user, 'link' => $link]);
        if ($test) {
            return true;
        }
        return false;
    }

    private function isTheAssetPublic(String $link): bool
    {
        $test = $this->entityManager->getRepository(UserAssets::class)->findOneBy(['link' => $link]);
        if ($test) {
            return $test->getIsPublic();
        }
        return false;
    }

    // Deletes the files (unless a duplicated row still uses them), then likes, reports and the row.
    private function removeGenerativeAssetWithFiles(GenerativeAssets $generativeAsset): array
    {
        $keys = array_merge([$generativeAsset->getName()], explode(',', (string) $generativeAsset->getCreationSteps()));
        $objects = [];
        foreach (array_unique(array_map('trim', $keys)) as $key) {
            if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $key)) {
                $objects[] = ['Key' => $key];
            }
        }

        $sharedCount = (int) $this->entityManager->getConnection()->executeQuery(
            "SELECT COUNT(*) FROM generative_assets g
             JOIN generative_assets o ON o.duplicate_key = g.duplicate_key AND o.name = g.name AND o.id <> g.id
             WHERE g.id = ?",
            [$generativeAsset->getId()]
        )->fetchOne();

        // Files go first: if S3 fails the row stays, so the deletion can be retried.
        if ($sharedCount === 0 && !empty($objects)) {
            try {
                $result = $this->clientS3->deleteObjects([
                    'Bucket' => $this->bucketGenerativeAssets,
                    'Delete' => ['Objects' => $objects, 'Quiet' => true],
                ]);
            } catch (S3Exception $e) {
                return ["success" => false, "message" => "storage_error"];
            }
            if (!empty($result['Errors'])) {
                return ["success" => false, "message" => "storage_error"];
            }
        }

        // Children removed explicitly, foreign keys are missing on some databases.
        foreach ([UserLikeImage::class => 'generativeAssets', GenerativeAssetsReport::class => 'generativeAsset'] as $entity => $field) {
            $this->entityManager->createQueryBuilder()
                ->delete($entity, 'c')
                ->where("c.$field = :asset")
                ->setParameter('asset', $generativeAsset)
                ->getQuery()
                ->execute();
        }
        $this->entityManager->remove($generativeAsset);
        $this->entityManager->flush();

        return ["success" => true, "message" => "deleted"];
    }

    private function countPendingReportedAssets(): int
    {
        return (int) $this->entityManager->getRepository(GenerativeAssetsReport::class)->createQueryBuilder('r')
            ->select('COUNT(DISTINCT r.generativeAsset)')
            ->where('r.resolvedAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    // Private images (premium, reported, legacy anonymous) are only visible to their owner.
    private function canSeeGenerativeAsset(GenerativeAssets $asset): bool
    {
        if ($asset->getIsPublic()) {
            return true;
        }
        $owner = $asset->getUser();
        return $owner !== null && !empty($_SESSION['id']) && $owner->getId() == $_SESSION['id'];
    }

    private function deleteMultipleAssetsS3($objects, $bucket)
    {
        try {
            $this->clientS3->deleteObjects([
                'Bucket' => $bucket,
                'Delete' => [
                    'Objects' => $objects,
                ],
            ]);
        } catch (S3Exception $e) {
            return [
                "success" => false,
                "error" => $e->getMessage(),
            ];
        }
    }

    private function getUrlUpload($object, $bucket, $contentType)
    {
        try {
            $cmd = $this->clientS3->getCommand('PutObject', [
                'Bucket' => $bucket,
                'Key' => "$object",
                'contentType' => $contentType,
            ]);
            $request = $this->clientS3->createPresignedRequest($cmd, '+2 minutes');
            return ['key' => $object, 'url' => (string) $request->getUri()];
        } catch (S3Exception $e) {
            return [
                "success" => false,
                "error" => $e->getMessage(),
            ];
        }
    }

    private function listObjectsFromBucket($bucket, $prefix = null)
    {
        try {
            $results = $this->clientS3->listObjectsV2([
                'Bucket' => $bucket,
                'Prefix' => $prefix,
            ]);
            return $results;
        } catch (S3Exception $e) {
            return [
                "success" => false,
                "error" => $e->getMessage(),
            ];
        }
    }

    // Keys are server-generated md5s; a shorter prefix would list every project's files in the bucket.
    private function isValidAssetKey($key): bool
    {
        return is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) === 1;
    }

    // Body must be a data: URI; never hand it to file_get_contents, which would open any path/URL/wrapper.
    private function decodeDataUri(string $uri): ?string
    {
        if (!preg_match('#^data:[^,]*?(;base64)?,#', $uri, $matches)) {
            return null;
        }
        $payload = substr($uri, strlen($matches[0]));
        if (empty($matches[1])) {
            return rawurldecode($payload);
        }
        $decoded = base64_decode($payload, true);
        return $decoded === false ? null : $decoded;
    }

    private function dataTypeFromExtension(String $fileName): ?String
    {
        $path = $fileName;
        $type = pathinfo($path, PATHINFO_EXTENSION);
        $dataType = "";
        $audio = ["mp3", "wav", "ogg", "flac", "aac", "m4a", "wma", "aiff", "ape", "mid", "mka", "mp2", "mp3", "mp4", "m4a", "m4b", "m4p", "m4r", "m4v", "mpa", "mpc", "mpp", "oga", "ogg", "opus", "ra", "rm", "rmi", "snd", "wav", "wma", "wv", "webm", "aac", "ac3", "aif", "aiff", "amr", "au", "caf", "dts", "flac", "m4a", "m4b", "m4p", "m4r", "m4v", "mp3", "mpc", "mpga", "oga", "ogg", "opus", "ra", "rm", "rmi", "snd", "wav", "wma", "wv", "webm"];
        $image = ["bmp", "gif", "ico", "jpeg", "jpg", "png", "psd", "svg", "tif", "tiff"];
        $video = ["3g2", "3gp", "3gp2", "3gpp", "asf", "avi", "flv", "m4v", "mov", "mp4", "mpg", "mpeg", "mpg4", "mpe", "mpv", "ogv", "qt", "swf", "vob", "wmv"];
        $text = ["csv", "doc", "docx", "html", "json", "log", "odp", "ods", "odt", "pdf", "ppt", "pptx", "rtf", "tex", "txt", "xls", "xlsx", "xml", "yaml", "yml"];
        $octet = ["bin"];

        if (in_array($type, $audio)) {
            $dataType = "audio/$type";
        } else if (in_array($type, $image)) {
            $dataType = "image/$type";
        } else if (in_array($type, $video)) {
            $dataType = "video/$type";
        } else if (in_array($type, $text)) {
            $dataType = "text/$type";
        } else if (in_array($type, $octet)) {
            $dataType = "application/octet-stream";
        } else {
            $dataType = false;
        }
        return $dataType;
    }

    private function createTokenAndOpenStack(String $name, String $password, String $tenant)
    {
        $this->token->create([
            'user' => [
                'name' => $name,
                'domain' => [
                    'name' => 'Default',
                ],
                'password' => $password,
            ],
        ]);

        $this->openstack = new OpenStack([
            'authUrl' => 'https://auth.cloud.ovh.net/v3/',
            'region' => 'GRA',
            'tenantName' => $tenant,
            'cachedToken' => $this->token->export(),
        ]);
    }

    private function isLogged()
    {
        if (empty($_SESSION['id'])) {
            return [
                "success" => false,
                "message" => "You must be logged in to access this feature.",
            ];
        }
    }


    private function findGenerativeAssetDuplicates(
        ?string $prompt,
        ?string $negativePrompt,
        $width,
        $height,
        $cfgScale,
        ?string $modelName
    ): array {
        return $this->entityManager
            ->getRepository(GenerativeAssets::class)
            ->getAllAssetsIfDuplicateExists($prompt, $negativePrompt, $width, $height, $cfgScale, $modelName);
    }

    private function generateUUIDv4()
    {
        // Générer 16 octets aléatoires
        $data = random_bytes(16);

        // Modifier les bits pour correspondre à l'UUID version 4
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // Version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // Variante RFC 4122

        // Convertir en format UUID
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private function isCreationStepsDuplicable(String $creationSteps)
    {
        $isDuplicable = false;
        if (is_string($creationSteps)) {
            $creationSteps = explode(',', $creationSteps);
            if (count($creationSteps) == 6) {
                $isDuplicable = true;
            }
        }
        return $isDuplicable;
    }
}

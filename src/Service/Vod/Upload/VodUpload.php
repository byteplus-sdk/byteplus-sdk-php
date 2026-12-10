<?php


namespace Byteplus\Service\Vod\Upload;


use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RetryMiddleware;
use Throwable;
use Byteplus\Service\Vod\Models\Business\StorageClassType;
use Byteplus\Service\Vod\Models\Business\PartUploadInfo;
use Byteplus\Service\Vod\Models\Business\VpcTosUploadAddress;
use Byteplus\Service\Vod\Models\Business\VodStoreInfo;
use Byteplus\Service\Vod\Models\Request\VodApplyUploadInfoRequest;
use Byteplus\Service\Vod\Models\Request\VodCommitUploadInfoRequest;
use Byteplus\Service\Vod\Models\Request\VodUploadMaterialRequest;
use Byteplus\Service\Vod\Models\Request\VodUploadMediaRequest;
use Byteplus\Service\Vod\Models\Request\VodParseUploadManifestRequest;
use Byteplus\Service\Vod\Models\Response\VodCommitUploadInfoResponse;
use Byteplus\Service\Vod\Vod;

const MinChunkSize = 1024 * 1024 * 20;
const LargeFileSize = 1024 * 1024 * 1024;
const UploadModeDirect = "direct";
const UploadModePart = "part";
const HeaderRequestId = "x-tos-request-id";
const HeaderEtag = "ETag";
const QuickCompleteModeEnable = "enable";

class VodUpload extends Vod
{
    /**
     * @param VodUploadMediaRequest $vodUploadMediaRequest
     * @return VodCommitUploadInfoResponse
     * @throws Exception
     * @throws Throwable
     */
    public function uploadMedia(VodUploadMediaRequest $vodUploadMediaRequest): VodCommitUploadInfoResponse
    {
        $filePath = $vodUploadMediaRequest->getFilePath();
        $isM3u8 = $this->isM3u8File($filePath);

        if ($isM3u8 && $vodUploadMediaRequest->getSupportParseManifest()) {
            $this->parseAndUploadM3U8Segments($vodUploadMediaRequest);
        }

        $applyRequest = new VodApplyUploadInfoRequest();
        $applyRequest->setSpaceName($vodUploadMediaRequest->getSpaceName());
        $applyRequest->setFileName($vodUploadMediaRequest->getFileName());
        $applyRequest->setFileExtension($vodUploadMediaRequest->getFileExtension());
        $applyRequest->setStorageClass($vodUploadMediaRequest->getStorageClass());
        $applyRequest->setUploadHostPrefer($vodUploadMediaRequest->getUploadHostPrefer());
        $applyRequest->setClientNetWorkMode($vodUploadMediaRequest->getClientNetWorkMode());
        $resp = $this->upload($applyRequest, $vodUploadMediaRequest->getFilePath());
        if ($resp[0] != 0) {
            throw new Exception($resp[1]);
        }
        $request = new VodCommitUploadInfoRequest();
        $request->setSpaceName($vodUploadMediaRequest->getSpaceName());
        $request->setSessionKey($resp[2]);
        $request->setCallbackArgs($vodUploadMediaRequest->getCallbackArgs());
        $request->setFunctions($vodUploadMediaRequest->getFunctions());
        try {
            return $this->commitUploadInfo($request);
        } catch (Throwable $e) {
            throw $e;
        }
    }

    private function isM3u8File(string $filePath): bool
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        return $extension === 'm3u8';
    }

    private function parseAndUploadM3U8Segments(VodUploadMediaRequest $vodUploadMediaRequest)
    {
        $spaceName = $vodUploadMediaRequest->getSpaceName();
        $filePath = $vodUploadMediaRequest->getFilePath();
        $seenFiles = [];
        $segments = [];

        $parse = function($currentPath, $relativePathPrefix) use (&$parse, &$seenFiles, &$segments, $spaceName) {
            if (!file_exists($currentPath)) {
                throw new Exception("m3u8 file not exists: " . $currentPath);
            }

            $manifestContent = file_get_contents($currentPath);

            $parseRequest = new VodParseUploadManifestRequest();
            $parseRequest->setSpaceName($spaceName);
            $parseRequest->setManifestType("m3u8");
            $parseRequest->setManifestContent($manifestContent);

            $parseResponse = $this->parseUploadManifest($parseRequest);
            if ($parseResponse->getResponseMetadata() != null && $parseResponse->getResponseMetadata()->getError() != null) {
                $errorJson = $parseResponse->getResponseMetadata()->getError()->serializeToJsonString();
                throw new Exception($errorJson);
            }

            $manifestDir = dirname($currentPath);
            if ($parseResponse->getResult() != null && $parseResponse->getResult()->getData() != null) {
                $mediaSegments = $parseResponse->getResult()->getData()->getMediaSegments();
                foreach ($mediaSegments as $segment) {
                    $segmentPath = $manifestDir . DIRECTORY_SEPARATOR . $segment;
                    if (isset($seenFiles[$segmentPath])) {
                        continue;
                    }
                    $seenFiles[$segmentPath] = true;

                    $segmentFileName = $segment;
                    if ($relativePathPrefix != "") {
                        $segmentFileName = $relativePathPrefix . DIRECTORY_SEPARATOR . $segmentFileName;
                    }

                    if (strtolower(pathinfo($segmentPath, PATHINFO_EXTENSION)) === 'm3u8') {
                        $subRelativePathPrefix = dirname($segmentFileName);
                        if ($subRelativePathPrefix === ".") {
                            $subRelativePathPrefix = "";
                        }
                        $parse($segmentPath, $subRelativePathPrefix);
                    }

                    $segments[] = [
                        'filePath' => $segmentPath,
                        'fileName' => $segmentFileName
                    ];
                }
            }
        };

        $parse($filePath, "");

        $pathPrefix = "";
        if ($vodUploadMediaRequest->getFileName() != "") {
            $pathPrefix = dirname($vodUploadMediaRequest->getFileName());
            if ($pathPrefix != ".") {
                $pathPrefix .= DIRECTORY_SEPARATOR;
            } else {
                $pathPrefix = "";
            }
        }

        foreach ($segments as $segment) {
            $segmentFileName = $pathPrefix . $segment['fileName'];
            $maxRetries = 3;
            $retryCount = 0;
            $success = false;

            while ($retryCount < $maxRetries && !$success) {
                try {
                    $applyRequest = new VodApplyUploadInfoRequest();
                    $applyRequest->setSpaceName($vodUploadMediaRequest->getSpaceName());
                    $applyRequest->setFileName($segmentFileName);
                    $applyRequest->setStorageClass($vodUploadMediaRequest->getStorageClass());
                    $applyRequest->setUploadHostPrefer($vodUploadMediaRequest->getUploadHostPrefer());
                    $applyRequest->setClientNetWorkMode($vodUploadMediaRequest->getClientNetWorkMode());
                    $applyRequest->setFileType("object");
                    $resp = $this->upload($applyRequest, $segment['filePath']);
                    if ($resp[0] != 0) {
                        throw new Exception($resp[1]);
                    }
                    $success = true;
                } catch (Exception $e) {
                    $retryCount++;
                    if ($retryCount >= $maxRetries) {
                        throw $e;
                    }
                    usleep(100000 * $retryCount);
                }
            }
        }
    }

    public function uploadMaterial(VodUploadMaterialRequest $vodUploadMaterialRequest): VodCommitUploadInfoResponse
    {
        $applyRequest = new VodApplyUploadInfoRequest();
        $applyRequest->setSpaceName($vodUploadMaterialRequest->getSpaceName());
        $applyRequest->setFileType($vodUploadMaterialRequest->getFileType());
        $applyRequest->setFileName($vodUploadMaterialRequest->getFileName());
        $applyRequest->setFileExtension($vodUploadMaterialRequest->getFileExtension());
        $applyRequest->setUploadHostPrefer($vodUploadMaterialRequest->getUploadHostPrefer());
        $applyRequest->setClientNetWorkMode($vodUploadMaterialRequest->getClientNetWorkMode());
        $resp = $this->upload($applyRequest, $vodUploadMaterialRequest->getFilePath());
        if ($resp[0] != 0) {
            throw new Exception($resp[1]);
        }
        $request = new VodCommitUploadInfoRequest();
        $request->setSpaceName($vodUploadMaterialRequest->getSpaceName());
        $request->setSessionKey($resp[2]);
        $request->setCallbackArgs($vodUploadMaterialRequest->getCallbackArgs());
        $request->setFunctions($vodUploadMaterialRequest->getFunctions());
        try {
            return $this->commitUploadInfo($request);
        } catch (Throwable $e) {
            throw $e;
        }
    }


    public function upload(VodApplyUploadInfoRequest $applyRequest, string $filePath): array
    {
        if (!file_exists($filePath)) {
            return array(-1, "file not exists", "", "");
        }
        try {
            $applyRequest->setFileSize(filesize($filePath));
            $response = $this->applyUploadInfo($applyRequest);
            if ($response->getResponseMetadata()->getError() != null) {
                return array(-1, $response->getResponseMetadata()->serializeToJsonString(), "", "");
            }

            // 内网上传
            $vpcTosUploadAddress = $response->getResult()->getData()->getVpcTosUploadAddress();
            if ($vpcTosUploadAddress != null) {
                $vpcRespCode = $this->vpcUploadFile($vpcTosUploadAddress, $filePath);
                if ($vpcRespCode != 0){
                    return array(-1, "vpc upload " . $filePath . " error", "", "");
                }

                $uploadAddress = $response->getResult()->getData()->getUploadAddress();
                $oid = ($uploadAddress->getStoreInfos())[0]->getStoreUri();
                $session = $uploadAddress->getSessionKey();
                return array(0, "", $session, $oid);
            }

            $uploadAddress = $response->getResult()->getData()->getUploadAddress();

            $uploadHost = ($uploadAddress->getUploadHosts())[0];
            $oid = ($uploadAddress->getStoreInfos())[0]->getStoreUri();
            $session = $uploadAddress->getSessionKey();

            $storeInfo = new VodStoreInfo();
            $storeInfo->mergeFrom(($uploadAddress->getStoreInfos())[0]);
            $respCode = $this->uploadFile($uploadHost, $storeInfo, $filePath, $applyRequest->getStorageClass());
            if ($respCode != 0) {
                return array(-1, "upload " . $filePath . " error", "", "");
            }

            return array(0, "", $session, $oid);
        } catch (Throwable $e) {
            return array(-1, $e->getMessage(), "", "");
        }
    }

    public function uploadFile(string $uploadHost, VodStoreInfo $storeInfo, string $filePath, int $storageClass): int
    {
        if (!file_exists($filePath)) {
            return -1;
        }

        $oid = $storeInfo->getStoreUri();
        $auth = $storeInfo->getAuth();

        $handlerStack = HandlerStack::create(new CurlHandler());
        $handlerStack->push(Middleware::retry($this->retryDecider(), $this->retryDelay()));

        $timeout = 30.0;
        $fileSize = filesize($filePath);

        if ($fileSize > LargeFileSize) {
            $timeout = 600.0;
        }
        $client = new Client([
            'base_uri' => "https://" . $uploadHost,
            'timeout' => $timeout,
            'handler' => $handlerStack,
        ]);

        if ($fileSize < MinChunkSize) {
            return $this->directUpload($oid, $auth, $filePath, $client, $storageClass);
        } else {
            return $this->chunkUpload($oid, $auth, $filePath, true, $client, $storageClass);
        }
    }

    private function retryDecider(): \Closure
    {
        return function ($retries,
                         Request $request,
                         ?Response $response = null,
                         ?RequestException $exception = null) {
            if ($retries >= 3) {
                return false;
            }
            return false;
        };
    }

    private function retryDelay(): \Closure
    {
        return function ($num) {
            return RetryMiddleware::exponentialDelay($num);
        };
    }

    private function directUpload(string $oid, string $auth, string $filePath, Client $client, int $storageClass): int
    {
        $content = file_get_contents($filePath);
        $crc32 = sprintf("%08x", crc32($content));
        $headers = ['Authorization' => $auth, 'Content-CRC32' => $crc32];

        if ($storageClass == StorageClassType::Archive) {
            $headers['X-Upload-Storage-Class'] = "archive";
        }

        $response = $client->put($oid, ["body" => $content, "headers" => $headers]);
        $directUploadResponse = json_decode((string)$response->getBody(), true);
        if (!isset($directUploadResponse["success"]) || $directUploadResponse["success"] != 0) {
            return -2;
        }
        return 0;
    }

    private function chunkUpload(string $oid, string $auth, string $filePath, bool $isLargeFile, Client $client, int $storageClass): int
    {
        $uploadID = $this->initUploadPart($oid, $auth, $isLargeFile, $client, $storageClass);
        if ($uploadID == "") {
            return -1;
        }
        $fileSize = filesize($filePath);
        $num = floor($fileSize / MinChunkSize);
        $lastNum = $num - 1;
        $fp = fopen($filePath, 'r');
        $checkSum = [];
        $objectContentType = "";
        for ($i = 0; $i < $lastNum; $i++) {
            $data = stream_get_contents($fp, MinChunkSize, $i * MinChunkSize);
            $partNumber = $i;
            if ($isLargeFile) {
                $partNumber = $partNumber + 1;
            }
            $uploadPartResp = $this->uploadPart($oid, $auth, $uploadID, $partNumber, $data, $isLargeFile, $client, $storageClass);
            $crc32 = $uploadPartResp[0];
            $oct = $uploadPartResp[1];
            if ($partNumber == 1) {
                $objectContentType = $oct;
            }
            if ($crc32 == "") {
                return -1;
            }
            $checkSum[] = $crc32;
        }
        $maxLength = $fileSize - $lastNum * MinChunkSize;
        $data = stream_get_contents($fp, $maxLength, $lastNum * MinChunkSize);
        if ($isLargeFile) {
            $lastNum = $lastNum + 1;
        }
        $uploadPartResp = $this->uploadPart($oid, $auth, $uploadID, $lastNum, $data, $isLargeFile, $client, $storageClass);
        $crc32 = $uploadPartResp[0];
        if ($crc32 == "") {
            return -1;
        }
        $checkSum[] = $crc32;
        return $this->uploadMergePart($oid, $auth, $uploadID, $objectContentType, $checkSum, $isLargeFile, $client, $storageClass);
    }

    private function initUploadPart(string $oid, string $auth, bool $isLargeFile, Client $client, int $storageClass)
    {
        $headers = ['Authorization' => $auth];
        if ($isLargeFile) {
            $headers['X-Storage-Mode'] = ['gateway'];
        }
        if ($storageClass == StorageClassType::Archive) {
            $headers['X-Upload-Storage-Class'] = ['archive'];
        }
        $response = $client->put($oid . '?uploads', ['headers' => $headers]);
        $initUploadResponse = json_decode((string)$response->getBody(), true);
        if (!isset($initUploadResponse["success"]) || $initUploadResponse["success"] != 0) {
            return "";
        }
        return $initUploadResponse['payload']['uploadID'];
    }

    private function uploadPart(string $oid, string $auth, string $uploadID, int $partNumber, $data, bool $isLargeFile, Client $client, int $storageClass): array
    {
        $uri = sprintf("%s?partNumber=%d&uploadID=%s", $oid, $partNumber, $uploadID);
        $crc32 = sprintf("%08x", crc32($data));
        $headers = ['Authorization' => $auth, 'Content-CRC32' => $crc32];
        if ($isLargeFile) {
            $headers['X-Storage-Mode'] = ['gateway'];
        }
        if ($storageClass == StorageClassType::Archive) {
            $headers['X-Upload-Storage-Class'] = ['archive'];
        }
        $response = $client->put($uri, ['headers' => $headers, 'body' => $data]);
        $uploadPartResponse = json_decode((string)$response->getBody(), true);
        if (!isset($uploadPartResponse["success"]) || $uploadPartResponse["success"] != 0) {
            return ["", ""];
        }
        return [$crc32, $uploadPartResponse["payload"]["meta"]["ObjectContentType"]];
    }

    private function uploadMergePart(string $oid, string $auth, string $uploadID, string $objectContentType, array $checkSum, bool $isLargeFile, Client $client, int $storageClass): int
    {
        $uri = sprintf("%s?uploadID=%s&ObjectContentType=%s", $oid, $uploadID, $objectContentType);
        $m = [];
        for ($i = 0; $i < count($checkSum); $i++) {
            $no = $i;
            if ($isLargeFile) {
                $no = $i + 1;
            }
            $m[] = sprintf("%d:%s", $no, $checkSum[$i]);
        }
        $body = implode(",", $m);
        $headers = ['Authorization' => $auth];
        if ($isLargeFile) {
            $headers['X-Storage-Mode'] = ['gateway'];
        }
        if ($storageClass == StorageClassType::Archive) {
            $headers['X-Upload-Storage-Class'] = ['archive'];
        }
        $response = $client->put($uri, ['headers' => $headers, 'body' => $body]);
        $uploadPartResponse = json_decode((string)$response->getBody(), true);
        if (!isset($uploadPartResponse["success"]) || $uploadPartResponse["success"] != 0) {
            return -1;
        }
        return 0;
    }


    public function vpcUploadFile(VpcTosUploadAddress $vpcUploadInfo, string $filePath): int
    {
        if (!file_exists($filePath)) {
            return -1;
        }

        if ($vpcUploadInfo->getQuickCompleteMode() == QuickCompleteModeEnable) {
            return 0;
        }

        $handlerStack = HandlerStack::create(new CurlHandler());
        $handlerStack->push(Middleware::retry($this->retryDecider(), $this->retryDelay()));

        $timeout = 900.0;

        $client = new Client([
            'timeout' => $timeout,
            'handler' => $handlerStack,
        ]);

        if ($vpcUploadInfo->getUploadMode() == UploadModeDirect) {
            return $this->vpcPut($vpcUploadInfo->getPutUrl(), $filePath, $client, iterator_to_array($vpcUploadInfo->getPutUrlHeaders()));
        } else if ($vpcUploadInfo->getUploadMode() == UploadModePart) {
            return $this->vpcPartUpload($vpcUploadInfo->getPartUploadInfo(), $filePath,  $client);
        }
        return -1;
    }

    private function vpcPartUpload(PartUploadInfo $partUploadInfo, string $filePath, Client $client): int
    {
        $fileSize = filesize($filePath);
        $chunkSize = $partUploadInfo->getPartSize();
        $num = floor($fileSize / $chunkSize);
        if ($fileSize % $chunkSize == 0) {
            $num--;
        }

        $partUrls = iterator_to_array($partUploadInfo->getPartPutUrls());
        $completeBody = ['Parts' => []];


        for ($i = 0; $i < $num; $i++) {
            $partNumber = $i + 1;

            $partResp = $this->vpcPartPut($partUrls[$i],$filePath, $i * $chunkSize, $chunkSize, $client,[]);
            if ($partResp['res'] != 0){
                return -1;
            }
            $completeBody['Parts'][] = ['PartNumber'=>$partNumber, 'ETag'=>$partResp['etag']];
        }

        $lastChunkSize = $fileSize - $num * $chunkSize;

        $partResp = $this->vpcPartPut($partUrls[$i],$filePath, $num * $chunkSize, $lastChunkSize, $client,[]);
        if ($partResp['res'] != 0){
            return -1;
        }
        $completeBody['Parts'][] = ['PartNumber'=>$num+1, 'ETag'=>$partResp['etag']];
        $postBody = json_encode($completeBody);

        return $this->vpcPost($partUploadInfo->getCompletePartUrl(), $postBody, $client, iterator_to_array($partUploadInfo->getCompleteUrlHeaders()));
    }

    public function vpcPartPut(string $url, string $filePath,int $offset, int $partSize, Client $client, array $headers): array
    {
        $res = ['res'=>0];
        try {
            $file = fopen($filePath, 'r');
            $fileSize = filesize($filePath);
            if ($offset < 0 || $offset > $fileSize) {
                throw new Exception('invalid offset');
            } else if ($offset > 0) {
                fseek($file, $offset, 0);
            }

            $body = new NoSeekStream(new LimitStream(new Stream($file), $partSize, $offset));
            $headers['Content-Length'] = $partSize;

            $response = $client->put($url, ["body" => $body, "headers" => $headers]);
            if ($response == null || $response->getStatusCode() != 200) {
                $reqId = $response->getHeaderLine(HeaderRequestId);
                echo 'Vpc Part Upload Failed. Req Id: ' . $reqId . PHP_EOL;
                $res['res'] = -1;
                return $res;
            }

            $etag = $response->getHeaderLine(HeaderEtag);
            $res['etag'] = $etag;
        } catch (Exception $e) {
            echo $e, "\n";
            $res['res'] = -2;
            return $res;
        } catch (Throwable $e) {
            echo $e, "\n";
            $res['res'] = -2;
            return $res;
        }

        return $res;
    }

    public function vpcPost(string $url,string $body, Client $client, array $headers): int
    {
        try {
            $response = $client->post($url, ["body" => $body, "headers" => $headers]);

            if ($response == null || $response->getStatusCode() != 200) {
                $reqId = $response->getHeaderLine(HeaderRequestId);
                echo 'Vpc Direct Upload Failed. Req Id: ' . $reqId . PHP_EOL;
                return -1;
            }

        } catch (Exception $e) {
            echo $e, "\n";
            return -2;
        } catch (Throwable $e) {
            echo $e, "\n";
            return -2;
        }
        return 0;
    }

    public function vpcPut(string $url, string $filePath, Client $client, array $headers): int
    {
        try {
            $file = fopen($filePath, 'r');
            $body = new NoSeekStream(new Stream($file));

            $response = $client->put($url, ["body" => $body, "headers" => $headers]);
            if ($response == null || $response->getStatusCode() != 200) {
                $reqId = $response->getHeaderLine(HeaderRequestId);
                echo 'Vpc Direct Upload Failed. Req Id: ' . $reqId . PHP_EOL;
                return -1;
            }

        } catch (Exception $e) {
            echo $e, "\n";
            return -2;
        } catch (Throwable $e) {
            echo $e, "\n";
            return -2;
        }

        return 0;
    }
}

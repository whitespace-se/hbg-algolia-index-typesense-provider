<?php

declare(strict_types=1);

namespace AlgoliaIndexTypesenseProvider\Provider\Typesense;

class TypesenseProvider implements \AlgoliaIndex\Provider\AbstractProvider
{
    private string $apiKey;
    private string $apiUrl;
    private string $collectionName;
    private array $settings;

    public function __construct(#[\SensitiveParameter] string $apiKey, string $apiUrl, string $collectionName, array $settings = [])
    {
        // \error_log(\json_encode([
        //     'apiKey' => $apiKey,
        //     'apiUrl' => $apiUrl,
        //     'collectionName' => $collectionName,
        //     'settings' => $settings
        // ]));
        $this->apiKey = $apiKey;
        $this->apiUrl = rtrim($apiUrl, '/');
        $this->collectionName = $collectionName;
    }

    private function sendRequest(string $method, string $endpoint, array $data = [], array $customHeaders = []): mixed
    {
        // Build full URL (attach query string for GET)
        $url = "{$this->apiUrl}{$endpoint}";
        if ($method === 'GET' && !empty($data)) {
            $url .= '?' . http_build_query($data);
        }

        // Default headers + any custom ones
        $headers = array_merge([
            'Content-Type: application/json',
            "X-TYPESENSE-API-KEY: {$this->apiKey}",
        ], $customHeaders);

        // Initialize cURL
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // Don't let cURL itself fail on HTTP 4xx/5xx; we want to capture the response body
        curl_setopt($ch, CURLOPT_FAILONERROR, false);

        // Attach JSON payload on POST/PUT/PATCH
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && !empty($data)) {
            $payload = json_encode($data);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        // Execute & gather info
        $responseRaw = curl_exec($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $transportError = curl_error($ch);
        curl_close($ch);

        if ($responseRaw === false) {
            return ['result' => [], 'error' => $transportError ?: 'No response from Typesense', 'statusCode' => $statusCode];
        }

        // Decode JSON (or fall back to raw if invalid JSON)
        $json = json_decode($responseRaw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $json = ['raw' => $responseRaw];
        }

        // Log the decoded response
        // error_log(json_encode($json));

        return [
            'result' => $json,
            'error' => $statusCode < 200 || $statusCode >= 300 ? $json['message'] ?? "Unexpected HTTP status $statusCode" : null,
            'statusCode' => $statusCode,
        ];
    }

    public static function getIndex()
    {
    }

    public function setSettings(array $settings = [])
    {
        $locale = substr(get_locale(), 0, 2);
        $collectionData = \apply_filters('AlgoliaIndexTypesenseProvider/CollectionSchema', [
            'name' => $this->collectionName,
            'fields' => \apply_filters('AlgoliaIndexTypesenseProvider/Fields', [
                ['name' => 'post_title', 'type' => 'string', 'locale' => $locale],
                ['name' => 'post_excerpt', 'type' => 'string', 'locale' => $locale],
                ['name' => 'content', 'type' => 'string', 'locale' => $locale],
                ['name' => 'permalink', 'type' => 'string'],
                ['name' => 'thumbnail_alt', 'type' => 'string', 'optional' => true, 'locale' => $locale],
                ['name' => 'tags', 'type' => 'string[]', 'facet' => true, 'optional' => true, 'locale' => $locale],
                [
                    'name' => 'categories',
                    'type' => 'string[]',
                    'facet' => true,
                    'optional' => true,
                    'locale' => $locale,
                ],
                ['name' => 'origin_site', 'type' => 'string', 'facet' => true],
                ['name' => '.*', 'type' => 'auto', 'locale' => $locale],
            ]),
        ]);

        $response = $this->sendRequest('POST', '/collections', $collectionData);

        if ($response['statusCode'] === 409) {
            $this->checkThumbnailAltSchema();
        } elseif ($response['error'] !== null) {
            $this->reportWriteFailure('create collection', $response);
        }
    }

    public function search(string $query)
    {
        $response = $this->sendRequest('GET', "/collections/{$this->collectionName}/documents/search", [
            'q' => $query,
            'query_by' => 'post_title,post_excerpt,content',
            'per_page' => 10,
        ]);

        if ($response['error']) {
            error_log(\json_encode($response['error']));
        }

        $response['result']['hits'] = array_map(static function (array $item) {
            return $item['document'];
        }, $response['result']['hits'] ?? []);

        return $response['result'];
    }

    /**
     * Raw document search for the same-origin proxy, which builds every parameter server-side.
     */
    public function searchDocuments(array $params): array
    {
        return $this->sendRequest('GET', '/collections/' . rawurlencode($this->collectionName) . '/documents/search', $params);
    }

    public function clearObjects()
    {
        // A truncate preserves inferred fields, so check even without --settings=true.
        if (!$this->checkThumbnailAltSchema()) {
            return null;
        }

        $response = $this->sendRequest('DELETE', "/collections/{$this->collectionName}/documents?truncate=true");
        if ($response['error'] !== null) {
            $this->reportWriteFailure('clear collection', $response);
        }
        return $response['result'];
    }

    private function checkThumbnailAltSchema(): bool
    {
        $response = $this->sendRequest('GET', '/collections/' . rawurlencode($this->collectionName));
        if ($response['error'] !== null) {
            $this->reportWriteFailure('check collection schema', $response);
            return false;
        }

        $fields = $response['result']['fields'] ?? null;
        if (!is_array($fields)) {
            $this->reportWriteFailure('check collection schema', [
                'statusCode' => $response['statusCode'],
                'error' => 'Typesense did not return a collection schema.',
            ]);
            return false;
        }

        $type = array_column($fields, 'type', 'name')['thumbnail_alt'] ?? null;
        if ($type === null || $type === 'string') {
            return true;
        }

        $this->reportWriteFailure('check collection schema', [
            'statusCode' => $response['statusCode'],
            'error' => "thumbnail_alt is {$type}; expected string. The collection was not cleared. Build and verify a replacement collection before switching search.",
        ]);
        return false;
    }

    private function reportWriteFailure(string $operation, array $response): void
    {
        $message = sprintf(
            'Typesense could not %s for "%s" (HTTP %d): %s',
            $operation,
            $this->collectionName,
            $response['statusCode'],
            $response['error'],
        );
        if (defined('WP_CLI') && WP_CLI) {
            // Algolia Index catches exceptions during indexing and may still print success.
            \WP_CLI::error($message);
        }

        error_log($message);
    }

    public function deleteObject(string $objectId)
    {
        $response = $this->sendRequest('DELETE', "/collections/{$this->collectionName}/documents/{$objectId}");
        if ($response['error']) {
            error_log(\json_encode($response['error']));
        }
        return $response['result'];
    }

    public function deleteObjects(array $objectIds)
    {
        foreach ($objectIds as $objectId) {
            $this->deleteObject($objectId);
        }
    }

    public function saveObject(array $object, array $options = [])
    {
        $data = \apply_filters('AlgoliaIndexTypesenseProvider/SaveObjectData', [
            ...$object,
            ...[
                'id' => $object['uuid'],
                'post_title' => html_entity_decode($object['post_title'] ?? ''),
                'post_excerpt' => html_entity_decode($object['post_excerpt'] ?? ''),
                'tags' => array_map(static fn($t) => html_entity_decode($t), $object['tags'] ?? []),
                'categories' => array_map(static fn($t) => html_entity_decode($t), $object['categories'] ?? []),
            ],
        ]);

        // Apply this after filters so the wildcard never receives a non-string alt value.
        $alt = $data['thumbnail_alt'] ?? null;
        $data['thumbnail_alt'] = is_scalar($alt) ? (string) $alt : '';

        $response = $this->sendRequest('POST', "/collections/{$this->collectionName}/documents?action=upsert", $data);

        if ($response['error'] !== null) {
            $this->reportWriteFailure('save document ' . $data['id'], $response);
            return null;
        }
        return $response['result'];
    }

    public function saveObjects(array $objects, array $options = [])
    {
        return array_map(function ($object) {
            return $this->saveObject($object);
        }, $objects);
    }

    public function getObjects(array $objectIds): array
    {
        // error_log('Typesense: getObjects');
        return array_filter(
            array_map(function ($id) {
                $response = $this->sendRequest('GET', "/collections/{$this->collectionName}/documents/{$id}");
                if ($response['error']) {
                    error_log(\json_encode($response['error']));
                    return null;
                }
                return $response['result'];
            }, $objectIds),
            static function ($i) {
                return $i !== null;
            },
        );
    }

    public function shouldSplitRecord(): bool
    {
        return false;
    }
}

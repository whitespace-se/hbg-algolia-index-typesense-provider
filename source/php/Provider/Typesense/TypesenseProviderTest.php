<?php

declare(strict_types=1);

namespace AlgoliaIndex\Provider {
    if (!interface_exists(AbstractProvider::class)) {
        interface AbstractProvider
        {
        }
    }
}

namespace {
    if (!function_exists('apply_filters')) {
        function apply_filters(string $hook, mixed $value): mixed
        {
            return $value;
        }
    }
}

namespace AlgoliaIndexTypesenseProvider\Provider\Typesense {
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    // The provider calls cURL unqualified, so PHP resolves these namespaced stubs first: no network.
    final class CurlStub
    {
        public static string $url = '';
        public static array $options = [];
        public static string $response = '';
        public static int $statusCode = 0;
    }

    function curl_init(string $url): string
    {
        CurlStub::$url = $url;
        return 'curl-stub';
    }

    function curl_setopt(string $handle, int $option, mixed $value): bool
    {
        CurlStub::$options[$option] = $value;
        return true;
    }

    function curl_exec(string $handle): string
    {
        return CurlStub::$response;
    }

    function curl_getinfo(string $handle, int $option): int
    {
        return CurlStub::$statusCode;
    }

    function curl_error(string $handle): string
    {
        return '';
    }

    function curl_close(string $handle): void
    {
    }

    class TypesenseProviderTest extends TestCase
    {
        #[DataProvider('successStatusCodes')]
        public function testSaveObjectUpsertsTheDocument(int $statusCode): void
        {
            CurlStub::$url = '';
            CurlStub::$options = [];
            CurlStub::$response = '{"id":"site-1-9246","post_title":"Updated"}';
            CurlStub::$statusCode = $statusCode;

            $provider = new TypesenseProvider('key', 'https://typesense.test/', 'site_prod');
            $result = $provider->saveObject(['uuid' => 'site-1-9246', 'post_title' => 'Updated']);

            $this->assertSame('https://typesense.test/collections/site_prod/documents?action=upsert', CurlStub::$url);
            $this->assertSame('POST', CurlStub::$options[CURLOPT_CUSTOMREQUEST]);
            $this->assertSame('site-1-9246', json_decode(CurlStub::$options[CURLOPT_POSTFIELDS], true)['id']);
            $this->assertSame(['id' => 'site-1-9246', 'post_title' => 'Updated'], $result);
        }

        public static function successStatusCodes(): array
        {
            return ['created' => [201], 'replaced' => [200]];
        }
    }
}

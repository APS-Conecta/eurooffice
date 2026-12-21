<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit;

use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\DocumentService;
use OCP\Http\Client\LocalServerException;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Test\TestCase;

#[CoversClass(DocumentService::class)]
class DocumentServiceTest extends TestCase {

    /** @var list<string> the URLs the mocked request() received */
    private array $requestedUrls = [];
    private const SECRET_TOO_SHORT = "The secret key must be at least 32 characters long. Generate a new one, for example with \"openssl rand -hex 32\", and set the same key in the Euro-Office DocumentServer and in the Nextcloud Office settings.";
    private const NOT_CONFIGURED = "Nextcloud Office app is not configured. Please contact admin";

    private static function convertRequest(): Request {
        return new Request("POST", "https://documentserver.example/converter");
    }

    public static function transientClassificationProvider(): array {
        $request = self::convertRequest();
        $cases = [];

        foreach ([400, 401, 403, 404, 408, 429, 500, 501, 502, 503, 504, 505] as $status) {
            $cases["HTTP " . $status] = [
                new RequestException("HTTP failure", $request, new Response($status)),
                in_array($status, [502, 503, 504], true),
            ];
        }

        $cases["connection failure"] = [new ConnectException("Connection failed", $request), true];
        $cases["request without response"] = [new RequestException("Request failed", $request), false];
        $cases["invalid configuration"] = [new InvalidArgumentException("Invalid URI"), false];
        $cases["blocked local address"] = [new LocalServerException("Local address blocked"), false];
        $cases["generic exception with gateway code"] = [new Exception("Configuration failed", 504), false];

        return $cases;
    }

    /**
     * isTransientConvertError() is private - classification is tested
     * directly via reflection rather than by driving the whole poll loop
     * (and its real sleep()s) for every exception type.
     */
    #[DataProvider("transientClassificationProvider")]
    public function testIsTransientConvertErrorClassification(Exception $exception, bool $expectedTransient): void {
        $service = $this->getMockBuilder(DocumentService::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();

        $method = new ReflectionMethod(DocumentService::class, "isTransientConvertError");
        $method->setAccessible(true);

        $this->assertSame($expectedTransient, $method->invoke($service, $exception));
    }

    public static function nonTransientExceptionProvider(): array {
        $request = self::convertRequest();

        return [
            "HTTP 500" => [new RequestException("HTTP failure", $request, new Response(500))],
            "request without response" => [new RequestException("Request failed", $request)],
            "invalid configuration" => [new InvalidArgumentException("Invalid URI")],
            "blocked local address" => [new LocalServerException("Local address blocked")],
        ];
    }

    /**
     * A non-transient failure (bad config, a non-gateway HTTP error, ...)
     * must propagate immediately - no retry, no polling, and importantly no
     * generic "-2 Timeout conversion error" replacing the real cause.
     */
    #[DataProvider("nonTransientExceptionProvider")]
    public function testNonTransientFailurePropagatesImmediately(Exception $exception): void {
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getConverterPollTimeout")->willReturn(120);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $appConfig->method("useDemo")->willReturn(false);

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();
        $service->expects($this->once())->method("request")->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );
    }

    /**
     * When every poll fails transiently and the deadline is reached before
     * DocumentServer ever answers, the real exception behind those failures
     * (most commonly a wrong or unreachable DocumentServerInternalUrl, which
     * surfaces as a connection exception) must be rethrown - not masked
     * behind the generic "-2 Timeout conversion error", which would read as
     * "DocumentServer is slow" rather than "DocumentServer is unreachable".
     *
     * getConverterPollTimeout() returns 0 so the deadline is already in the
     * past once the first (and only) request fails, keeping this test fast
     * and deterministic - no real sleep() is reached.
     */
    public function testRethrowsLastTransientExceptionWhenDeadlineExpiresWithoutAnyResponse(): void {
        $exception = new ConnectException("Connection failed", self::convertRequest());

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getConverterPollTimeout")->willReturn(0);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $appConfig->method("useDemo")->willReturn(false);

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();
        $service->expects($this->once())->method("request")->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );
    }

    /**
     * A transient failure followed by a successful response must return
     * that response normally - the earlier failure must not leak into the
     * result, and a later timeout in the same call (not exercised here)
     * must still report the generic -2 rather than re-surfacing this
     * already-recovered-from exception.
     */
    public function testRecoversAfterTransientFailureAndClearsLastException(): void {
        $exception = new ConnectException("Connection failed", self::convertRequest());
        $successBody = json_encode(["endConvert" => true, "fileUrl" => "https://documentserver.example/converted.pdf"]);

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getConverterPollTimeout")->willReturn(30);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $appConfig->method("useDemo")->willReturn(false);

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();

        $callCount = 0;
        $service->expects($this->exactly(2))
            ->method("request")
            ->willReturnCallback(function () use (&$callCount, $exception, $successBody) {
                $callCount++;
                if ($callCount === 1) {
                    throw $exception;
                }
                return $successBody;
            });

        $response = $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );

        $this->assertSame(true, $response["endConvert"]);
        $this->assertSame("https://documentserver.example/converted.pdf", $response["fileUrl"]);
    }

    /**
     * DocumentServer endpoints are concatenated onto the internal base URL
     * with no separator, so the base must resolve to a URL ending in exactly
     * one trailing slash, wherever the value was stored: in the app config,
     * in the system config, or (an empty internal value) in the public
     * DocumentServerUrl the getter falls back to.
     *
     * @return array<string, array{string, string, ?array, string}>
     */
    public static function documentServerInternalUrlProvider(): array {
        $urlWithoutSlash = "https://documentserver.example/eurooffice";
        $urlWithSlash = $urlWithoutSlash . "/";

        return [
            "stored value without trailing slash" => [$urlWithoutSlash, "", null, $urlWithSlash],
            "stored value with trailing slash" => [$urlWithSlash, "", null, $urlWithSlash],
            "system config value without trailing slash" => ["", "", ["DocumentServerInternalUrl" => $urlWithoutSlash], $urlWithSlash],
            "system config value with trailing slash" => ["", "", ["DocumentServerInternalUrl" => $urlWithSlash], $urlWithSlash],
            "public DocumentServerUrl fallback without trailing slash" => ["", $urlWithoutSlash, null, $urlWithSlash],
        ];
    }

    /**
     * A DocumentService wired to a real AppConfig whose stored and system
     * values come from the provider row, with request() replaced so the
     * URL each endpoint builds can be asserted.
     */
    private function serviceForInternalUrl(string $storedInternal, string $storedPublic, ?array $systemConfig, string $requestBody): DocumentService {
        $storedValues = [
            "DocumentServerInternalUrl" => $storedInternal,
            "DocumentServerUrl" => $storedPublic,
        ];

        $appConfig = $this->createStub(IAppConfig::class);
        $appConfig->method("getValueString")->willReturnCallback(
            static function (string $app, string $key, string $default = "") use ($storedValues): string {
                return $storedValues[$key] ?? $default;
            }
        );

        $config = $this->createStub(IConfig::class);
        $config->method("getSystemValue")->willReturnCallback(
            static function (string $key) use ($systemConfig): mixed {
                return $key === "eurooffice" ? $systemConfig : null;
            }
        );

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                new AppConfig(
                    "eurooffice",
                    $appConfig,
                    $config,
                    $this->createStub(LoggerInterface::class),
                    $this->createStub(ICacheFactory::class),
                ),
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();

        $this->requestedUrls = [];
        $service->method("request")->willReturnCallback(
            function (string $url) use ($requestBody): string {
                $this->requestedUrls[] = $url;
                return $requestBody;
            }
        );

        return $service;
    }

    /**
     * The healthcheck request must go to <base>/healthcheck.
     */
    #[DataProvider("documentServerInternalUrlProvider")]
    public function testHealthcheckRequestBuildsUrlAgainstSlashedBase(string $storedInternal, string $storedPublic, ?array $systemConfig, string $expectedBase): void {
        $service = $this->serviceForInternalUrl($storedInternal, $storedPublic, $systemConfig, "true");

        $this->assertTrue($service->healthcheckRequest());
        $this->assertSame([$expectedBase . "healthcheck"], $this->requestedUrls);
    }

    /**
     * The converter request must go to <base>/converter, not
     * <base-without-slash>converter.
     */
    #[DataProvider("documentServerInternalUrlProvider")]
    public function testConvertRequestBuildsUrlAgainstSlashedBase(string $storedInternal, string $storedPublic, ?array $systemConfig, string $expectedBase): void {
        $service = $this->serviceForInternalUrl(
            $storedInternal,
            $storedPublic,
            $systemConfig,
            (string)json_encode(["endConvert" => true, "fileUrl" => "https://documentserver.example/converted.pdf"])
        );

        $response = $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );

        $this->assertTrue($response["endConvert"]);
        $this->assertSame([$expectedBase . "converter?shardKey=revision"], $this->requestedUrls);
    }

    /**
     * The command-service request must go to
     * <base>/coauthoring/CommandService.ashx.
     */
    #[DataProvider("documentServerInternalUrlProvider")]
    public function testCommandRequestBuildsUrlAgainstSlashedBase(string $storedInternal, string $storedPublic, ?array $systemConfig, string $expectedBase): void {
        $service = $this->serviceForInternalUrl(
            $storedInternal,
            $storedPublic,
            $systemConfig,
            (string)json_encode(["error" => 0])
        );

        $response = $service->commandRequest("info");

        $this->assertSame(0, $response["error"]);
        $this->assertSame([$expectedBase . "coauthoring/CommandService.ashx"], $this->requestedUrls);
    }

    public static function secretProvider(): array {
        return [
            "short secret" => ["secret", self::SECRET_TOO_SHORT],
            "31 characters" => [str_repeat("a", 31), self::SECRET_TOO_SHORT],
            "32 characters" => [str_repeat("a", 32), self::NOT_CONFIGURED],
            "16 multibyte characters, 32 bytes" => [str_repeat("é", 16), self::SECRET_TOO_SHORT],
            "32 multibyte characters" => [str_repeat("é", 32), self::NOT_CONFIGURED],
            "no secret" => ["", self::NOT_CONFIGURED],
        ];
    }

    #[DataProvider("secretProvider")]
    public function testCheckDocServiceUrlValidatesSecretLength(string $secret, string $expectedError): void {
        $trans = $this->createStub(IL10N::class);
        $trans->method("t")->willReturnArgument(0);

        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method("getAbsoluteURL")->willReturn("https://cloud.example.com/");

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerUrl")->willReturn("https://docs.example.com/");
        $appConfig->method("getDocumentServerSecret")->willReturn($secret);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("");

        $documentService = new DocumentService(
            $trans,
            $appConfig,
            $urlGenerator,
            $this->createStub(Crypt::class),
            $this->createStub(LoggerInterface::class),
        );

        $this->assertSame([$expectedError, null], $documentService->checkDocServiceUrl());
    }
}

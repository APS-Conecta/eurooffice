<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Controller\EditorController;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\DocumentService;
use OCA\Eurooffice\EmailManager;
use OCA\Eurooffice\FileUtility;
use OCA\Eurooffice\KeyManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\IRootFolder;
use OCP\IAvatarManager;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(EditorController::class)]
class EditorControllerTest extends TestCase {

    private MockObject&IInitialState $initialState;

    /** @var list<string> initial-state keys published by the controller */
    private array $providedStateKeys = [];

    private function createController(): EditorController {
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getDocumentServerUrl")->willReturn("https://documentserver.example");

        $userSession = $this->createMock(IUserSession::class);
        $userSession->method("isLoggedIn")->willReturn(true);

        $this->initialState = $this->createMock(IInitialState::class);
        $this->initialState->method("provideInitialState")->willReturnCallback(
            function (string $key, mixed $value): void {
                $this->providedStateKeys[] = $key;
            }
        );

        return new EditorController(
            "eurooffice",
            $this->createMock(IRequest::class),
            $this->createMock(IRootFolder::class),
            $userSession,
            $this->createMock(IUserManager::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(IL10N::class),
            $this->createMock(LoggerInterface::class),
            $appConfig,
            $this->createMock(Crypt::class),
            $this->createMock(IManager::class),
            $this->createMock(IGroupManager::class),
            $this->createMock(FileUtility::class),
            $this->createMock(IAvatarManager::class),
            $this->createMock(EmailManager::class),
            $this->createMock(DocumentService::class),
            $this->createMock(KeyManager::class),
            null,
            null,
            $this->initialState,
        );
    }

    public function testIndexDoesNotPublishAssistantAvailability(): void {
        $controller = $this->createController();

        $response = $controller->index(42, "/foo/doc.docx");

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertNotContains(
            "assistant-enabled",
            $this->providedStateKeys,
            "The editor page must not publish Assistant availability; the suite no longer ships Assistant."
        );
    }
}

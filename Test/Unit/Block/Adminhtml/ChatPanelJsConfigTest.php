<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use MagoAssistant\Mago\Api\PanelConfigProviderInterface;
use MagoAssistant\Mago\Block\Adminhtml\ChatPanel;
use MagoAssistant\Mago\Model\Voice\PanelConfig as VoicePanelConfig;
use MagoAssistant\Mago\Service\Command\CommandRegistry;
use MagoAssistant\Mago\Service\Command\CommandRunner;
use MagoAssistant\Mago\Service\Form\BlockedFormFields;
use MagoAssistant\Mago\Service\Form\FormPolicy;
use MagoAssistant\Mago\Service\Skills\Configuration\BlockedConfigPaths;
use MagoAssistant\Mago\Service\Skills\ResultLimit;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Service\Url\AdminPath;
use MagoAssistant\Mago\Service\Welcome\ExampleQuestions;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConfigRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeDesignConfigMetadata;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLocaleResolver;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeObjectManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePanelConfigProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the JSON the panel publishes as window.MAGO_CONFIG. Everything the panel script reads is
 * a key in it, so a change here is a contract change.
 */
class ChatPanelJsConfigTest extends TestCase
{
    #[Test]
    public function itPublishesTheSameConfigKeysInTheSameOrder(): void
    {
        $config = json_decode($this->panel()->getJsConfig(), true, 512, JSON_THROW_ON_ERROR);

        // The translations are the one key whose content is not pinned here: only where it sits
        self::assertSame(22, array_search('i18n', array_keys($config), true));
        self::assertNotSame([], $config['i18n']);
        unset($config['i18n']);

        self::assertSame([
            'streamUrl' => 'https://shop.test/admin/mago/chat/stream/',
            'historyUrl' => 'https://shop.test/admin/mago/chat/history/',
            'loadUrl' => 'https://shop.test/admin/mago/chat/load/',
            'deleteUrl' => 'https://shop.test/admin/mago/chat/delete/',
            'confirmUrl' => 'https://shop.test/admin/mago/chat/confirm/',
            'rejectUrl' => 'https://shop.test/admin/mago/chat/reject/',
            'addonsUrl' => 'https://shop.test/admin/mago/chat/addons/',
            'flagUrl' => 'https://shop.test/admin/mago/chat/flag/',
            'statusUrl' => 'https://shop.test/admin/mago/chat/status/',
            'exportUrl' => 'https://shop.test/admin/mago/chat/export/',
            'exportMaxRows' => ResultLimit::EXPORT_MAX,
            'apiBaseUrl' => 'https://shop.test/admin/rest/V1/assistant/',
            'adminPath' => '/admin/',
            'isStreamingEnabled' => false,
            'imageUploadsEnabled' => false,
            'formFieldCap' => 600,
            'formValueLengthCap' => 500,
            'formOptionCap' => 50,
            'formByteCap' => 200000,
            'formDenyNamespaces' => (new FormPolicy())->getDeniedNamespacePatterns(),
            'formDenyRoutes' => (new FormPolicy())->getDeniedRoutePatterns(),
            'formBlockedFields' => $this->blockedFormFields()->getBlockedFieldPaths(),
            'voiceInput' => false,
        ], $config);
    }

    #[Test]
    public function itAddsTheKeysOfAProvider(): void
    {
        $config = json_decode(
            $this->panel(new FakePanelConfigProvider(['expandUrl' => 'https://shop.test/admin/projects/']))
                ->getJsConfig(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame('https://shop.test/admin/projects/', $config['expandUrl']);
        // Appended after the core keys, so the core order does not move
        self::assertSame('expandUrl', array_key_last($config));
    }

    #[Test]
    public function itKeepsItsOwnKeyWhenAProviderUsesTheSameName(): void
    {
        $config = json_decode(
            $this->panel(new FakePanelConfigProvider(['streamUrl' => 'https://evil.test/', 'adminPath' => '/x/']))
                ->getJsConfig(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame('https://shop.test/admin/mago/chat/stream/', $config['streamUrl']);
        self::assertSame('/admin/', $config['adminPath']);
    }

    #[Test]
    public function itLetsALaterProviderOverrideAnEarlierOne(): void
    {
        $config = json_decode(
            $this->panel(new FakePanelConfigProvider(['a' => 1]), new FakePanelConfigProvider(['a' => 2]))
                ->getJsConfig(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(2, $config['a']);
    }

    protected function setUp(): void
    {
        // The backend Template base class fetches two helpers through the ObjectManager
        ObjectManager::setInstance(new FakeObjectManager([
            JsonHelper::class => $this->createStub(JsonHelper::class),
            DirectoryHelper::class => $this->createStub(DirectoryHelper::class),
        ]));
    }

    private function blockedFormFields(): BlockedFormFields
    {
        return new BlockedFormFields(new BlockedConfigPaths(), new FakeDesignConfigMetadata());
    }

    private function panel(PanelConfigProviderInterface ...$providers): ChatPanel
    {
        $context = $this->createStub(Context::class);
        $context->method('getUrlBuilder')->willReturn(new FakeBackendUrl());

        return new ChatPanel(
            context: $context,
            configRepository: new FakeConfigRepository(),
            adminSession: $this->createStub(AdminSession::class),
            json: new Json(),
            toolRegistry: $this->createStub(ToolRegistry::class),
            commandRegistry: new CommandRegistry(),
            commandRunner: $this->createStub(CommandRunner::class),
            formPolicy: new FormPolicy(),
            blockedFormFields: $this->blockedFormFields(),
            exampleQuestions: $this->createStub(ExampleQuestions::class),
            voicePanelConfig: new VoicePanelConfig(new FakeConfigRepository(), new FakeLocaleResolver()),
            adminPath: new AdminPath(new FakeBackendUrl()),
            panelConfigProviders: $providers
        );
    }
}

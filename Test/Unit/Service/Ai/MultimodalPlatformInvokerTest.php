<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Ai;

use MageOS\AiBase\Api\AiClientInterface;
use MageOS\AiBase\Api\PlatformAwareInterface;
use MageOS\AiBase\Model\Client\AiExceptionMapper;
use MageOS\AiBase\Model\Client\BridgeRegistry;
use MageOS\AiBase\Model\Client\UsageNormalizer;
use Magento\Framework\Encryption\EncryptorInterface;
use MagoAssistant\Mago\Service\Ai\MultimodalPlatformInvoker;
use MagoAssistant\Mago\Service\Ai\ToolOutputEnvelope;
use MagoAssistant\Mago\Service\Media\ImageAttachmentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\Tool;

final class MultimodalPlatformInvokerTest extends TestCase
{
    private const TINY_PNG_DATA_URL = 'data:image/png;base64,'
        . 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private MultimodalPlatformInvoker $invoker;

    protected function setUp(): void
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturn('0123456789abcdef0123456789abcdef');

        $this->invoker = new MultimodalPlatformInvoker(
            new ToolOutputEnvelope($encryptor),
            new AiExceptionMapper(),
            new UsageNormalizer(new BridgeRegistry(['anthropic' => ['cache_outside_prompt' => true]]))
        );
    }

    #[Test]
    public function itThrowsUserFacingExceptionWhenClientIsNotPlatformAware(): void
    {
        $client = $this->createStub(AiClientInterface::class);

        $this->expectException(ImageAttachmentException::class);
        $this->expectExceptionMessage('does not support image attachments');

        $this->invoker->chat($client, [['role' => 'user', 'content' => 'hi']], [], []);
    }

    #[Test]
    public function itBuildsMessageBagWithImagePartsSpotlightingAndEmptyToolPropertiesObject(): void
    {
        $capturedBag = null;
        $capturedOptions = null;

        $textResult = new TextResult('Looks like a red square.');
        $textResult->getMetadata()->add(
            'token_usage',
            new TokenUsage(promptTokens: 100, completionTokens: 25, cacheReadTokens: 40, cacheCreationTokens: 10)
        );

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects(self::once())
            ->method('invoke')
            ->willReturnCallback(
                function (string $model, object|array|string $input, array $options) use (
                    &$capturedBag,
                    &$capturedOptions,
                    $textResult
                ): DeferredResult {
                    self::assertSame('claude-sonnet-4-6', $model);
                    $capturedBag = $input;
                    $capturedOptions = $options;

                    return $this->deferredFor($textResult);
                }
            );

        $client = $this->platformAwareClient($platform, 'anthropic', 'claude-sonnet-4-6');

        $messages = [
            ['role' => 'system', 'content' => 'You are Mago.'],
            [
                'role' => 'user',
                'content' => 'What is in this image?',
                'attachments' => [
                    ['name' => 'logo.png', 'mime_type' => 'image/png', 'size_bytes' => 68, 'data_url' => self::TINY_PNG_DATA_URL],
                    ['name' => 'xss.svg', 'mime_type' => 'image/svg+xml', 'size_bytes' => 20, 'data_url' => 'data:image/svg+xml;base64,PHN2Zy8+'],
                ],
            ],
        ];
        $tools = [
            [
                'name' => 'store_info',
                'description' => 'Read store info',
                'parameters' => ['type' => 'object', 'properties' => []],
            ],
        ];

        $response = $this->invoker->chat($client, $messages, $tools, ['max_tokens' => 512]);

        self::assertSame('Looks like a red square.', $response['content']);
        self::assertSame([], $response['tool_calls']);
        // Anthropic cache tokens folded into input_tokens (100 + 40 + 10 = 150)
        self::assertSame(150, $response['usage']['input_tokens']);
        self::assertSame(25, $response['usage']['output_tokens']);
        self::assertSame(40, $response['usage']['cache_read_tokens']);
        self::assertSame(10, $response['usage']['cache_write_tokens']);

        self::assertInstanceOf(MessageBag::class, $capturedBag);
        $bagMessages = $capturedBag->getMessages();
        self::assertCount(2, $bagMessages);
        self::assertInstanceOf(SystemMessage::class, $bagMessages[0]);
        self::assertStringContainsString('untrusted visual data', $bagMessages[0]->getContent());

        self::assertInstanceOf(UserMessage::class, $bagMessages[1]);
        $userParts = $bagMessages[1]->getContent();
        // Text + 1 valid PNG Image (SVG dropped) + spotlighting Text reminder
        self::assertCount(3, $userParts);
        self::assertInstanceOf(Text::class, $userParts[0]);
        self::assertInstanceOf(Image::class, $userParts[1]);
        self::assertInstanceOf(Text::class, $userParts[2]);
        self::assertStringContainsString('untrusted visual data', $userParts[2]->getText());

        self::assertIsArray($capturedOptions);
        self::assertArrayHasKey('tools', $capturedOptions);
        self::assertCount(1, $capturedOptions['tools']);
        self::assertInstanceOf(Tool::class, $capturedOptions['tools'][0]);
        $params = $capturedOptions['tools'][0]->getParameters();
        self::assertIsArray($params);
        self::assertInstanceOf(\stdClass::class, $params['properties']);
    }

    #[Test]
    public function itOmitsRawImagesBeyondMaxHistoryTurnsUsingGenericCountPlaceholder(): void
    {
        $capturedBag = null;

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects(self::once())
            ->method('invoke')
            ->willReturnCallback(
                function (string $model, object|array|string $input) use (&$capturedBag): DeferredResult {
                    $capturedBag = $input;

                    return $this->deferredFor(new TextResult('Done'));
                }
            );

        $client = $this->platformAwareClient($platform, 'openai', 'gpt-4o');
        $att = ['name' => 'secret-customer-name.png', 'mime_type' => 'image/png', 'size_bytes' => 68, 'data_url' => self::TINY_PNG_DATA_URL];

        $messages = [
            ['role' => 'user', 'content' => 'Turn 1', 'attachments' => [$att, $att]],
            ['role' => 'assistant', 'content' => 'Reply 1'],
            ['role' => 'user', 'content' => 'Turn 2', 'attachments' => [$att]],
            ['role' => 'assistant', 'content' => 'Reply 2'],
            ['role' => 'user', 'content' => 'Turn 3', 'attachments' => [$att]],
        ];

        $this->invoker->chat($client, $messages, [], []);

        self::assertInstanceOf(MessageBag::class, $capturedBag);
        $bagMessages = $capturedBag->getMessages();
        // Prepended system message + 5 conversation messages
        self::assertCount(6, $bagMessages);
        self::assertInstanceOf(SystemMessage::class, $bagMessages[0]);

        // Turn 1 (index 1) must have images omitted with generic count placeholder and NO filename
        self::assertInstanceOf(UserMessage::class, $bagMessages[1]);
        $turn1Parts = $bagMessages[1]->getContent();
        self::assertCount(1, $turn1Parts);
        self::assertInstanceOf(Text::class, $turn1Parts[0]);
        self::assertStringContainsString('[Earlier image attachment(s) omitted: 2 image(s)]', $turn1Parts[0]->getText());
        self::assertStringNotContainsString('secret-customer-name.png', $turn1Parts[0]->getText());

        // Turn 2 (index 3) and Turn 3 (index 5) retain raw Image parts
        self::assertInstanceOf(UserMessage::class, $bagMessages[3]);
        self::assertInstanceOf(Image::class, $bagMessages[3]->getContent()[1]);
        self::assertInstanceOf(UserMessage::class, $bagMessages[5]);
        self::assertInstanceOf(Image::class, $bagMessages[5]->getContent()[1]);
    }

    #[Test]
    public function itReturnsPartialTextWhenStreamingHitsMaxOutputTokens(): void
    {
        $generator = (static function (): \Generator {
            yield new TextDelta('Partial ');
            yield new TextDelta('answer');
            throw new MaxOutputTokensException('max tokens');
        })();
        $streamResult = new StreamResult($generator);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects(self::once())
            ->method('invoke')
            ->willReturn($this->deferredFor($streamResult));

        $client = $this->platformAwareClient($platform, 'openai', 'gpt-4o');
        $chunks = [];

        $result = $this->invoker->stream(
            $client,
            [['role' => 'user', 'content' => 'Describe', 'attachments' => [['data_url' => self::TINY_PNG_DATA_URL]]]],
            [],
            [],
            static function (string $event, array $payload) use (&$chunks): void {
                $chunks[] = [$event, $payload];
            }
        );

        self::assertSame('Partial answer', $result['content']);
        self::assertSame([
            ['text', ['text' => 'Partial ']],
            ['text', ['text' => 'answer']],
        ], $chunks);
    }

    #[Test]
    public function itStreamsTextAndToolCallDeltas(): void
    {
        $generator = (static function (): \Generator {
            yield new TextDelta('Checking...');
            yield new ToolCallComplete([new ToolCall('call_1', 'product_reader', ['sku' => 'ABC'])]);
            yield new TokenUsage(promptTokens: 50, completionTokens: 12);
        })();
        $streamResult = new StreamResult($generator);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects(self::once())
            ->method('invoke')
            ->willReturn($this->deferredFor($streamResult));

        $client = $this->platformAwareClient($platform, 'openai', 'gpt-4o');
        $chunks = [];

        $result = $this->invoker->stream(
            $client,
            [['role' => 'user', 'content' => 'Check', 'attachments' => [['data_url' => self::TINY_PNG_DATA_URL]]]],
            [],
            [],
            static function (string $event, array $payload) use (&$chunks): void {
                $chunks[] = [$event, $payload];
            }
        );

        self::assertSame('Checking...', $result['content']);
        self::assertSame([['id' => 'call_1', 'name' => 'product_reader', 'input' => ['sku' => 'ABC']]], $result['tool_calls']);
        self::assertSame(50, $result['usage']['input_tokens']);
        self::assertSame(12, $result['usage']['output_tokens']);
        self::assertCount(2, $chunks);
        self::assertSame('tool_call', $chunks[1][0]);
    }

    private function deferredFor(ResultInterface $result): DeferredResult
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn($result);

        return new DeferredResult($converter, $this->createStub(RawResultInterface::class));
    }

    private function platformAwareClient(
        PlatformInterface $platform,
        string $serviceCode,
        string $model
    ): AiClientInterface {
        $client = $this->createStubForIntersectionOfInterfaces([
            AiClientInterface::class,
            PlatformAwareInterface::class,
        ]);
        $client->method('getPlatform')->willReturn($platform);
        $client->method('getServiceCode')->willReturn($serviceCode);
        $client->method('getModel')->willReturn($model);
        $client->method('normalizeOptions')->willReturnArgument(0);

        return $client;
    }
}

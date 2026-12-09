<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\View;

use Magento\Framework\Escaper;
use Magento\Framework\Math\Random;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Helper\SecureHtmlRender\HtmlRenderer;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\ZendEscaper;
use MagoAssistant\Mago\Model\Theme\AccentTokens;

/**
 * Renders view/adminhtml/templates/chat/panel.phtml against a stub block, so a test can pin
 * the HTML the panel produces. The stub answers the methods the template calls with fixed data.
 */
trait RendersPanelTemplate
{
    /**
     * @param array<string, string> $overrides values for the stub block, keyed by property name
     */
    private function renderPanel(array $overrides = []): string
    {
        $block = new class ($overrides) {
            /** @var array<string, mixed> */
            private array $values;

            /** @var \Closure(string, string): string */
            public \Closure $renderChild;

            /** @var \Closure(object): string */
            public \Closure $renderBootstrap;

            /** @var \Closure(object): string */
            public \Closure $renderConversation;

            /**
             * @param array<string, mixed> $overrides
             */
            public function __construct(array $overrides)
            {
                $this->values = array_merge([
                    'accentColor' => '#E65000',
                    'textColor' => '#FFFFFF',
                    'canUse' => true,
                    // The chat bar is pinned by the E2E specs; off here keeps the fixtures to the panel itself
                    'chatBarEnabled' => false,
                    'jsConfig' => '{"streamUrl":"https://admin.test/mago/chat/stream","i18n":{}}',
                    'skills' => '[]',
                    'commands' => '[]',
                    'welcomeTitle' => null,
                    'welcomeText' => null,
                    'welcomeExtra' => '',
                ], $overrides);
            }

            public function isVisible(): bool
            {
                return true;
            }

            public function getChildHtml(string $alias): string
            {
                return match ($alias) {
                    'mago.theme.tokens' => ($this->renderChild)(
                        $this->values['accentColor'],
                        $this->values['textColor']
                    ),
                    'mago.bootstrap' => ($this->renderBootstrap)($this),
                    'mago.conversation' => ($this->renderConversation)($this),
                    'mago.welcome.extra' => $this->values['welcomeExtra'],
                    default => '',
                };
            }

            public function getAccentColor(): string
            {
                return $this->values['accentColor'];
            }

            public function getTextColor(): string
            {
                return $this->values['textColor'];
            }

            public function getAssistantName(): string
            {
                return 'Mago';
            }

            public function getAdminFirstName(): string
            {
                return 'Ada';
            }

            public function getWelcomeTitle(): ?string
            {
                return $this->values['welcomeTitle'];
            }

            public function getWelcomeText(): ?string
            {
                return $this->values['welcomeText'];
            }

            public function canUseAssistant(): bool
            {
                return $this->values['canUse'];
            }

            public function isChatBarEnabled(): bool
            {
                return $this->values['chatBarEnabled'];
            }

            /**
             * @return array<int, array{question: string, icon: string}>
             */
            public function getExampleQuestions(): array
            {
                return [['question' => 'Which products are low on stock?', 'icon' => 'stock']];
            }

            public function getJsConfig(): string
            {
                return $this->values['jsConfig'];
            }

            public function getFormKey(): string
            {
                return 'form-key-123';
            }

            public function getSkillsJson(): string
            {
                return $this->values['skills'];
            }

            public function getCommandsJson(): string
            {
                return $this->values['commands'];
            }
        };

        $escaper = $this->escaper();
        $templates = dirname(__DIR__, 3) . '/view/adminhtml/templates/chat/';
        $block->renderChild = fn(string $accent, string $text): string => $this->renderThemeTokens(
            $templates . 'theme-tokens.phtml',
            $escaper,
            $accent,
            $text
        );
        $block->renderBootstrap = fn(object $self): string => $this->renderFile(
            $templates . 'bootstrap.phtml',
            $self,
            $escaper
        );
        $block->renderConversation = fn(object $self): string => $this->renderFile(
            $templates . 'conversation.phtml',
            $self,
            $escaper
        );

        return $this->renderFile($templates . 'panel.phtml', $block, $escaper);
    }

    private function renderThemeTokens(string $file, Escaper $escaper, string $accent, string $text): string
    {
        $tokens = new class ($accent, $text) {
            public function __construct(private readonly string $accent, private readonly string $text)
            {
            }

            /**
             * @return array<string, string>
             */
            public function getAccentTokens(): array
            {
                return (new AccentTokens())->derive($this->accent, $this->text);
            }
        };

        return $this->renderFile($file, $tokens, $escaper);
    }

    private function renderFile(string $file, object $block, Escaper $escaper): string
    {
        $secureRenderer = new SecureHtmlRenderer(new HtmlRenderer($escaper), new Random());

        return (static function (
            object $block,
            Escaper $escaper,
            SecureHtmlRenderer $secureRenderer,
            string $file
        ): string {
            ob_start();
            include $file;
            return (string)ob_get_clean();
        })($block, $escaper, $secureRenderer, $file);
    }

    /**
     * The escaper looks inline translation up through the ObjectManager, which a unit test does
     * not have, so it is handed one that is switched off.
     */
    private function escaper(): Escaper
    {
        $escaper = new Escaper();
        $inline = new class implements InlineInterface {
            public function getAdditionalHtmlAttribute($tagName = null)
            {
                return null;
            }

            public function isAllowed()
            {
                return false;
            }

            public function processResponseBody(&$body, $isJson = false)
            {
                return $this;
            }

            public function getParser()
            {
                throw new \LogicException('Inline translation is off in this test');
            }
        };
        (new \ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());

        return $escaper;
    }

    private function panelFixture(string $name): string
    {
        return (string)file_get_contents(__DIR__ . '/_files/' . $name);
    }
}

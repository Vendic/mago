<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\View;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the HTML of the chat panel. The panel is a refactoring target (theme tokens, bootstrap
 * partial, conversation markup move out of it); if one of these fixtures has to change, the
 * panel's behaviour changed and the change is not a refactor.
 */
class PanelTemplateTest extends TestCase
{
    use RendersPanelTemplate;

    #[Test]
    public function itRendersTheSamePanelForTheDefaultAccent(): void
    {
        self::assertSame($this->panelFixture('panel-default.html'), $this->renderPanel());
    }

    #[Test]
    public function itRendersTheSameTokensForADarkAccent(): void
    {
        self::assertSame(
            $this->panelFixture('panel-dark-accent.html'),
            $this->renderPanel(['accentColor' => '#0A2540', 'textColor' => '#FFFFFF'])
        );
    }

    #[Test]
    public function itRendersTheSameTokensForALightAccent(): void
    {
        self::assertSame(
            $this->panelFixture('panel-light-accent.html'),
            $this->renderPanel(['accentColor' => '#F5D76E', 'textColor' => '#1A1A1A'])
        );
    }

    #[Test]
    public function itRendersAWelcomeIntroSetThroughLayout(): void
    {
        $html = $this->renderPanel([
            'welcomeTitle' => 'Hello <there>',
            'welcomeText' => 'Custom intro',
            'welcomeExtra' => '<p id="extra">More</p>',
        ]);

        self::assertStringContainsString('Hello &lt;there&gt;', $html);
        self::assertStringContainsString('Custom intro', $html);
        self::assertStringContainsString('<p id="extra">More</p>', $html);
        self::assertStringNotContainsString('what needs doing?', $html);
        self::assertStringNotContainsString('Ask about your catalog', $html);
    }

    #[Test]
    public function itRendersTheSameLockedNoticeWithoutAccess(): void
    {
        self::assertSame($this->panelFixture('panel-locked.html'), $this->renderPanel(['canUse' => false]));
    }
}

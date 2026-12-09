<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Config;

use Magento\Store\Api\Data\StoreInterface;

/**
 * Config repository interface
 * @api
 */
interface RepositoryInterface
{
    public const EXTENSION_CODE = 'MagoAssistant_Mago';
    public const XML_PATH_EXTENSION_ENABLE = 'mago/general/enabled';
    public const XML_PATH_DEBUG = 'mago/debug/debug';
    public const XML_PATH_PAYLOAD_RETENTION_DAYS = 'mago/debug/payload_retention_days';
    public const XML_PATH_HISTORY_RETENTION_DAYS = 'mago/privacy/history_retention_days';
    public const XML_PATH_AI_SERVICE = 'mago/api/ai_service';
    public const XML_PATH_MAX_TOKENS = 'mago/api/max_tokens';
    public const XML_PATH_STREAMING = 'mago/api/streaming';
    public const XML_PATH_SYSTEM_PROMPT = 'mago/chat/system_prompt';
    public const XML_PATH_MAX_TOOL_ITERATIONS = 'mago/chat/max_tool_iterations';
    public const XML_PATH_MAX_RESPONSE_TOKENS = 'mago/tools/max_response_tokens';
    public const XML_PATH_ALLOW_REINDEX = 'mago/tools/allow_reindex';
    public const XML_PATH_CUSTOMER_NOTIFICATION_INTERVAL = 'mago/tools/customer_notification_interval';
    public const XML_PATH_ACCENT_COLOR = 'mago/chat/accent_color';
    public const XML_PATH_TEXT_COLOR = 'mago/chat/text_color';
    public const XML_PATH_ASSISTANT_NAME = 'mago/chat/assistant_name';
    public const XML_PATH_LANGUAGE = 'mago/chat/language';
    public const XML_PATH_ANSWER_WIDGETS = 'mago/chat/answer_widgets';
    public const XML_PATH_IMAGE_UPLOADS = 'mago/chat/image_uploads';
    public const XML_PATH_DISPLAY_MODE = 'mago/chat/display_mode';
    public const DISPLAY_MODE_BOTH = 'both';
    public const DISPLAY_MODE_BUTTON = 'button';
    public const DISPLAY_MODE_CHAT_BAR = 'chat_bar';
    public const XML_PATH_VOICE_INPUT = 'mago/voice/enabled';
    public const XML_PATH_ADDONS_ENABLED = 'mago/addons/enabled';
    public const XML_PATH_DOCS_ENABLED = 'mago/docs/enabled';
    public const XML_PATH_DOCS_SOURCE_REPO = 'mago/docs/source_repo';
    public const XML_PATH_DOCS_REF = 'mago/docs/ref';
    public const XML_PATH_DOCS_TOP_K = 'mago/docs/top_k';
    /**
     * @return string
     */
    public function getExtensionVersion(): string;

    /**
     * @return string
     */
    public function getExtensionCode(): string;

    /**
     * @return string
     */
    public function getMagentoVersion(): string;

    /**
     * Whether the assistant is switched on. Read at default scope only, so a website or store view
     * setting can never switch it back on after it was switched off.
     *
     * @param int|null $storeId Ignored; kept so existing callers keep working
     * @return bool
     */
    public function isEnabled(?int $storeId = null): bool;

    /**
     * @param int|null $storeId
     * @return StoreInterface
     */
    public function getStore(?int $storeId = null): StoreInterface;

    /**
     * @return string
     */
    public function getSupportLink(): string;

    /**
     * @return bool
     */
    public function isDebugEnabled(): bool;

    /**
     * @return int
     */
    public function getPayloadRetentionDays(): int;

    /**
     * @return int
     */
    public function getHistoryRetentionDays(): int;

    /**
     * Row id of the MageOS_AiBase service the assistant runs on.
     *
     * Empty means "whichever service is usable first", which is what a single-provider store wants
     * and what a fresh install has. Credentials, model and endpoint all live on that row, under
     * Stores > Configuration > Mage-OS > AI Configuration.
     *
     * @return string
     */
    public function getAiServiceId(): string;

    /**
     * @return int
     */
    public function getMaxTokens(): int;

    /**
     * @return bool
     */
    public function isStreamingEnabled(): bool;

    /**
     * @return string
     */
    public function getSystemPrompt(): string;

    /**
     * @return int
     */
    public function getMaxToolIterations(): int;

    /**
     * @return int
     */
    public function getMaxResponseTokens(): int;

    /**
     * @return bool
     */
    public function isReindexAllowed(): bool;

    /**
     * Minutes Mago waits before it e-mails the customer of the same order again, 0 when unlimited
     *
     * @return int
     */
    public function getCustomerNotificationInterval(): int;

    /**
     * @return string
     */
    public function getAccentColor(): string;

    /**
     * @return string
     */
    public function getTextColor(): string;

    /**
     * @return string
     */
    public function getAssistantName(): string;

    /**
     * @return string
     */
    public function getLanguage(): string;

    /**
     * Whether the assistant may answer with the chat panel's widgets (```mago blocks)
     *
     * @return bool
     */
    public function isAnswerWidgetsEnabled(): bool;

    /**
     * Whether admins may attach images to chat messages.
     */
    public function isImageUploadsEnabled(): bool;

    /**
     * How admins open the chat: the header button, the chat bar at the bottom of the page, or both
     *
     * @return string One of the DISPLAY_MODE_* constants
     */
    public function getDisplayMode(): string;

    /**
     * Whether the chat panel offers a microphone button (browser speech recognition)
     *
     * @return bool
     */
    public function isVoiceInputEnabled(): bool;

    /**
     * Whether the dashboard may show the add-on feed
     *
     * @return bool
     */
    public function isAddonFeedEnabled(): bool;

    /**
     * @return bool
     */
    public function isDocsEnabled(): bool;

    /**
     * @return string
     */
    public function getDocsSourceRepo(): string;

    /**
     * @return string
     */
    public function getDocsRef(): string;

    /**
     * @return int
     */
    public function getDocsTopK(): int;
}

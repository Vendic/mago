<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Config;

use Magento\Config\Model\ResourceModel\Config as ConfigData;
use Magento\Config\Model\ResourceModel\Config\Data\CollectionFactory as ConfigDataCollectionFactory;
use Magento\Framework\App\Config\ScopeCodeResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\Locale\ResolverInterface as LocaleResolver;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepositoryInterface;

class Repository extends System\BaseRepository implements ConfigRepositoryInterface
{
    private const DEFAULT_ACCENT_COLOR = '#F26322';
    private const DEFAULT_TEXT_COLOR = '#FFFFFF';

    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        ConfigDataCollectionFactory $configDataCollectionFactory,
        ConfigData $config,
        Json $json,
        ProductMetadataInterface $metadata,
        EncryptorInterface $encryptor,
        ResourceConnection $resourceConnection,
        ScopeCodeResolver $scopeCodeResolver,
        DateTime $dateTime,
        ComponentRegistrarInterface $componentRegistrar,
        FileDriver $fileDriver,
        private readonly SystemPromptBuilder $systemPromptBuilder,
        private readonly LocaleResolver $localeResolver
    ) {
        parent::__construct(
            $storeManager,
            $scopeConfig,
            $configDataCollectionFactory,
            $config,
            $json,
            $metadata,
            $encryptor,
            $resourceConnection,
            $scopeCodeResolver,
            $dateTime,
            $componentRegistrar,
            $fileDriver
        );
    }

    public function getExtensionVersion(): string
    {
        return 'v' . ($this->getComposerData()['version'] ?? '0.0.0');
    }

    public function getMagentoVersion(): string
    {
        return $this->metadata->getVersion();
    }

    /**
     * The kill switch, read at default scope only. A website or store view setting must not switch
     * the assistant back on after an admin switched it off: REST calls run in the scope of the
     * store in their URL, so a store override would quietly win there. $storeId is kept for the
     * interface and ignored.
     */
    public function isEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_EXTENSION_ENABLE, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    public function getSupportLink(): string
    {
        return '';
    }

    public function getExtensionCode(): string
    {
        return self::EXTENSION_CODE;
    }

    public function isDebugEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_DEBUG);
    }

    public function getPayloadRetentionDays(): int
    {
        // Non-numeric/negative config falls back to 30 rather than failing open to keep-forever
        $value = $this->getStoreValue(self::XML_PATH_PAYLOAD_RETENTION_DAYS);
        return ctype_digit($value) ? (int)$value : 30;
    }

    public function getHistoryRetentionDays(): int
    {
        // Non-numeric/negative config falls back to 90 rather than failing open to keep-forever
        $value = $this->getStoreValue(self::XML_PATH_HISTORY_RETENTION_DAYS);
        return ctype_digit($value) ? (int)$value : 90;
    }

    public function getAiServiceId(): string
    {
        return trim((string)$this->getStoreValue(self::XML_PATH_AI_SERVICE));
    }

    public function getMaxTokens(): int
    {
        return (int)($this->getStoreValue(self::XML_PATH_MAX_TOKENS) ?: 4096);
    }

    public function isStreamingEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_STREAMING);
    }

    public function getSystemPrompt(): string
    {
        $custom = $this->getStoreValue(self::XML_PATH_SYSTEM_PROMPT);
        $base = $this->systemPromptBuilder->build(
            $this->getLanguage(),
            date('Y-m-d'),
            $this->localeResolver->getLocale()
        );

        return $custom ? $base . "\n\n" . $custom : $base;
    }

    public function getMaxToolIterations(): int
    {
        return (int)($this->getStoreValue(self::XML_PATH_MAX_TOOL_ITERATIONS) ?: 10);
    }

    public function getMaxResponseTokens(): int
    {
        return (int)($this->getStoreValue(self::XML_PATH_MAX_RESPONSE_TOKENS) ?: 4000);
    }

    public function isReindexAllowed(): bool
    {
        return $this->isSetFlag(self::XML_PATH_ALLOW_REINDEX);
    }

    public function getCustomerNotificationInterval(): int
    {
        // Non-numeric config falls back to 60 rather than failing open to unlimited e-mail
        $value = $this->getStoreValue(self::XML_PATH_CUSTOMER_NOTIFICATION_INTERVAL);
        return ctype_digit($value) ? (int)$value : 60;
    }

    public function getAccentColor(): string
    {
        return $this->getColor(self::XML_PATH_ACCENT_COLOR, self::DEFAULT_ACCENT_COLOR);
    }

    public function getTextColor(): string
    {
        return $this->getColor(self::XML_PATH_TEXT_COLOR, self::DEFAULT_TEXT_COLOR);
    }

    /**
     * Templates print the color unescaped inside <style>, so anything but #RRGGBB falls back to the default.
     */
    private function getColor(string $path, string $default): string
    {
        $value = $this->getStoreValue($path);
        return HexColor::isValid($value) ? $value : $default;
    }

    public function getAssistantName(): string
    {
        return $this->getStoreValue(self::XML_PATH_ASSISTANT_NAME) ?: 'Mago';
    }

    public function getLanguage(): string
    {
        return $this->getStoreValue(self::XML_PATH_LANGUAGE) ?: 'auto';
    }

    public function isAnswerWidgetsEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_ANSWER_WIDGETS);
    }

    public function isImageUploadsEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_IMAGE_UPLOADS, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    public function getDisplayMode(): string
    {
        $mode = $this->getStoreValue(self::XML_PATH_DISPLAY_MODE, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);

        // Anything else would leave admins without a way to open the chat
        return in_array($mode, [self::DISPLAY_MODE_BUTTON, self::DISPLAY_MODE_CHAT_BAR], true)
            ? $mode
            : self::DISPLAY_MODE_BOTH;
    }

    public function isVoiceInputEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_VOICE_INPUT, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    public function isAddonFeedEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_ADDONS_ENABLED, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    public function isDocsEnabled(): bool
    {
        return $this->isSetFlag(self::XML_PATH_DOCS_ENABLED, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    public function getDocsSourceRepo(): string
    {
        $value = trim($this->getStoreValue(self::XML_PATH_DOCS_SOURCE_REPO, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT));
        return $value !== '' ? $value : 'mage-os/mirror-commerce-admin.en';
    }

    public function getDocsRef(): string
    {
        $value = trim($this->getStoreValue(self::XML_PATH_DOCS_REF, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT));
        return $value !== '' ? $value : 'main';
    }

    public function getDocsTopK(): int
    {
        return (int)($this->getStoreValue(self::XML_PATH_DOCS_TOP_K, null, ScopeConfigInterface::SCOPE_TYPE_DEFAULT) ?: 5);
    }
}

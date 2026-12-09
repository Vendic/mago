<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Media;

use Magento\Framework\Exception\LocalizedException;

/**
 * Raised when an uploaded or stored image attachment violates validation rules
 * or cannot be handled by the configured AI service.
 *
 * Registered as user-facing in ErrorReporter so the administrator sees the
 * actionable message directly instead of a generic error reference.
 */
class ImageAttachmentException extends LocalizedException
{
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dtos;

use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use InvalidArgumentException;

final readonly class ReadActionInboxInput
{
    public ?string $before;
    public bool $unreadOnly;
    public ?string $source;
    public ?string $category;

    public function __construct(mixed $before = null, mixed $unreadOnly = 'false', mixed $source = null, mixed $category = null)
    {
        $this->before = $before === null ? null : NotificationInput::uuid($before);
        $unread = is_scalar($unreadOnly) ? filter_var($unreadOnly, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        if ($unread === null) {
            throw new InvalidArgumentException('Invalid unread filter.');
        }
        $this->unreadOnly = $unread;
        $this->source = $source === null ? null : NotificationInput::category($source);
        $this->category = $category === null ? null : NotificationInput::category($category);
    }
}

<?php

declare(strict_types=1);

namespace App\Settings\Application;

final class SettingValidationError extends \InvalidArgumentException
{
    public function __construct(string $message, public readonly string $settingKey)
    {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace App\Notification;

enum ReminderKind
{
	case Due;
	case Sliding;
}

<?php

namespace App\Modules\Focus\Enums;

enum FocusSessionStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}

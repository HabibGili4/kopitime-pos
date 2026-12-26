<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Completed = 'completed';
}

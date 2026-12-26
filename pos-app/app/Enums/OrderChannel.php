<?php

namespace App\Enums;

enum OrderChannel: string
{
    case DineIn = 'dine_in';
    case Takeaway = 'takeaway';
    case GroupOjol = 'group_ojol';
}

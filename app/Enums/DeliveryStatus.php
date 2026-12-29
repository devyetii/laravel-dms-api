<?php

namespace App\Enums;

enum DeliveryStatus: string
{
    case New = 'New';
    case Assigned = 'Assigned';
    case PickedUp = 'PickedUp';
    case Delivered = 'Delivered';
}

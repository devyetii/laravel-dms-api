<?php

namespace App\Enums;

enum AgentMessageType: string
{
    case LocationUpdate = 'LocationUpdate';
    case PickedUp = 'PickedUp';
    case Delivered = 'Delivered';
    case ClockIn = 'ClockIn';
    case ClockOut = 'ClockOut';
}


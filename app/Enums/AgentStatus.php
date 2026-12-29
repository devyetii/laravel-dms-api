<?php

namespace App\Enums;

enum AgentStatus {
    case ClockedOut;
    case Available;
    case Busy;
}

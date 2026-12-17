<?php

namespace App\Enums;

enum OtpPurpose: string
{
    case Register = 'register';
    case SetPassword = 'set_password';
}

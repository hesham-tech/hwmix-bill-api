<?php
namespace App\Actions\Auth;

class VerifyForgotPasswordOtpAction
{
    public function execute(string $email, string $otp): bool
    {
        return app(\App\Services\PasswordRecovery::class)->verify($email,$otp);
    }
}

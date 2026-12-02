<?php
namespace App\Actions\Auth;

class ResetPasswordAction
{
    public function execute(string $email, string $otp, string $password): void
    {
        app(\App\Services\PasswordRecovery::class)->reset($email,$otp,$password);
    }
}

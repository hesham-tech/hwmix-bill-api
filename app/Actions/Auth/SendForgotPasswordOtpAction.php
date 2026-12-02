<?php

/**
 * كلاس مسؤول عن توليد رمز التحقق OTP وحفظه في جدول استعادة البيانات وإرساله للمستخدم بالبريد
 */

namespace App\Actions\Auth;

use App\Mail\SendOtpMail;
use Illuminate\Support\Facades\Mail;
use Modules\Notification\Models\MailSetting;
use Modules\Notification\Services\DynamicMailer;

class SendForgotPasswordOtpAction
{
    /**
     * تنفيذ عملية توليد وإرسال رمز التحقق
     *
     * @param string $email البريد الإلكتروني للمستلم
     * @return void
     */
    public function execute(string $email, ?string $frontendUrl = null): void
    {
        $issued = app(\App\Services\PasswordRecovery::class)->issue($email);
        if (!$issued) return;
        [$user, $otp] = $issued;

        // 4. إرسال البريد الإلكتروني عبر خادم بريد الشركة النشطة أو خادم النظام الافتراضي
        $companyId = $user->active_company_id ?? null;
        $mailSetting = $companyId
            ? MailSetting::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('deleted_at')->first()
            : null;

        if (!$mailSetting || empty($mailSetting->mail_host)) {
            $masterCompanyId = env('SYSTEM_MASTER_COMPANY_ID', 1);
            $mailSetting = MailSetting::withoutGlobalScopes()->where('company_id', $masterCompanyId)->whereNull('deleted_at')->first();
        }

        if ($mailSetting && !empty($mailSetting->mail_host)) {
            // استخدام المايلر الديناميكي الخاص بالشركة
            $mailer = DynamicMailer::getMailer($mailSetting);
            $mailer->to($email)->send(new SendOtpMail($email, $otp, $frontendUrl));
        } else {
            // استخدام خادم البريد الافتراضي للنظام
            Mail::to($email)->send(new SendOtpMail($email, $otp, $frontendUrl));
        }
    }
}

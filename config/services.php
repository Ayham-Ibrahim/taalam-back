<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    // إحصائيات الزوار بلوحة تحكم الأدمن (GA4 Data API) — ملف الـservice account يُقرأ من
    // storage/app/private (خارج git) لا .env، لأنه JSON كامل لا قيمة سطر واحد.
    'google_analytics' => [
        'property_id' => env('GOOGLE_ANALYTICS_PROPERTY_ID'),
        'credentials_path' => storage_path('app/private/google-analytics-service-account.json'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    // Meta Conversions API — أي قيمة فارغة من الاثنين الأوّلين = الإرسال معطّل بالكامل.
    // test_event_code للاختبار فقط (staging): الأحداث تظهر في Test Events ولا تُحسب في الحملات
    'meta' => [
        'pixel_id' => env('META_PIXEL_ID'),
        'access_token' => env('META_CAPI_ACCESS_TOKEN'),
        'test_event_code' => env('META_TEST_EVENT_CODE'),
        'graph_version' => env('META_GRAPH_VERSION', 'v21.0'),
    ],

    // WhatsApp Cloud API — إرسال فقط (قوالب معتمدة)، بلا استقبال ولا webhook. معطّلة ما دام
    // enabled=false أو أي من token/phone_number_id فارغاً؛ phone_number_id هو معرّف الرقم في
    // صفحة API Setup لدى Meta، لا رقم الهاتف نفسه
    'whatsapp' => [
        'enabled' => env('WHATSAPP_ENABLED', false),
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        // معرّف حساب واتساب للأعمال (WABA) — لجلب القوالب المعتمدة في صفحة رسائل الأدمن فقط
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
        'default_language' => env('WHATSAPP_DEFAULT_LANGUAGE', 'ar'),
        // قالب من فئة Authentication بزر "نسخ الرمز" — راجع WhatsAppMessage::otpCode
        'otp_template' => env('WHATSAPP_OTP_TEMPLATE'),
        'otp_language' => env('WHATSAPP_OTP_LANGUAGE', 'ar'),
        // قالبا تذكيرات تجديد الاشتراك (فئة Utility) — راجع BookingSubscriptionEnded/RenewalReminder
        'subscription_ended_template' => env('WHATSAPP_SUBSCRIPTION_ENDED_TEMPLATE'),
        'renewal_reminder_template' => env('WHATSAPP_RENEWAL_REMINDER_TEMPLATE'),
    ],

    // دولة الأرقام المحلية بلا رمز دولة (بيانات قديمة) — راجع PhoneNormalizer
    'phone' => [
        'default_region' => env('PHONE_DEFAULT_REGION', 'AE'),
    ],

    'bbb' => [
        'url' => env('BBB_URL'),
        'secret' => env('BBB_SECRET'),
        'checksum_algorithm' => env('BBB_CHECKSUM_ALGORITHM', 'sha1'),
        // للتطوير المحلي فقط (APP_ENV=local): تُعتبر الغرف موجودة بلا خادم BBB
        'fake_rooms' => env('BBB_FAKE_ROOMS', false),
    ],

];

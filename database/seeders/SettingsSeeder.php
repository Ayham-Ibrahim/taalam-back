<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * إعدادات النظام القابلة للتعديل من لوحة الأدمن.
 * ⚠️ لا تُكتب أي من هذه القيم مباشرةً في الكود (hardcoded).
 */
class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            // ═══════ التسعير ═══════
            [
                'key' => 'default_platform_margin_percent',
                'value' => '60',
                'type' => 'decimal',
                'group' => 'pricing',
                'label_ar' => 'نسبة المنصة الافتراضية (%)',
                'description' => 'قيمة مقترحة تظهر للأدمن عند الموافقة على الباقة — قابلة للتعديل لكل باقة على حدة',
            ],
            [
                'key' => 'min_platform_margin_percent',
                'value' => '10',
                'type' => 'decimal',
                'group' => 'pricing',
                'label_ar' => 'الحد الأدنى لنسبة المنصة (%)',
            ],
            [
                'key' => 'max_platform_margin_percent',
                'value' => '200',
                'type' => 'decimal',
                'group' => 'pricing',
                'label_ar' => 'الحد الأقصى لنسبة المنصة (%)',
            ],
            [
                'key' => 'default_currency',
                'value' => 'AED',
                'type' => 'string',
                'group' => 'pricing',
                'label_ar' => 'العملة الافتراضية',
            ],
            // ═══════ الحجز والمواعيد ═══════
            [
                'key' => 'booking_payment_hold_minutes',
                'value' => '15',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'مدة حجز الموعد مؤقتاً أثناء الدفع (دقيقة)',
            ],
            [
                'key' => 'booking_slot_step_minutes',
                'value' => '30',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'خطوة أوقات البداية ضمن نطاق الباقة (دقيقة)',
                'description' => 'المعلم يحدد نطاقاً (مثلاً 10:00–13:00) فيختار الطالب بداية الجلسة كل هذه المدة من بدايته',
            ],
            [
                'key' => 'booking_min_notice_hours',
                'value' => '3',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'أقل مدة بين الحجز وموعد الجلسة (ساعة)',
                'description' => 'الحجز فوري بلا موافقة المعلم — هذه المهلة تمنحه وقتاً للتحضير',
            ],
            [
                'key' => 'booking_max_advance_days',
                'value' => '90',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'أبعد موعد يمكن حجزه مقدماً (يوم)',
            ],
            [
                'key' => 'max_pending_payment_bookings',
                'value' => '3',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'أقصى عدد حجوزات غير مدفوعة للطالب في نفس الوقت',
                'description' => 'كل حجز غير مدفوع يحجز مواعيد المعلم طوال مهلة الدفع',
            ],
            [
                'key' => 'booking_extension_window_days',
                'value' => '30',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'مهلة تمديد الاشتراك بعد آخر جلسة (يوم)',
                'description' => 'يستطيع الطالب طلب جلسات إضافية بنفس سعر جلسة اشتراكه ما دام الاشتراك قائماً أو خلال هذه المدة من نهاية آخر جلسة فيه، وبعدها يشترك في الباقة من جديد',
            ],
            [
                'key' => 'renewal_reminders_enabled',
                'value' => '1',
                'type' => 'boolean',
                'group' => 'booking',
                'label_ar' => 'تذكيرات تجديد الاشتراك',
                'description' => 'عند تفعيلها: بريد وإشعار للطالب وللمعلم حين تبقى جلسة واحدة، وتذكير للطالب بعد الانتهاء، وتنبيه للإدارة إن لم يجدد. بريد الانتهاء نفسه يُرسَل دائماً',
            ],
            [
                'key' => 'renewal_reminder_days',
                'value' => '3',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'تذكير الطالب بالتجديد بعد انتهاء اشتراكه (يوم)',
                'description' => 'تذكير واحد بالبريد والإشعار إن لم يحجز الطالب أي باقة خلال هذه المدة من انتهاء آخر جلسة. صفر: بلا تذكير',
            ],
            [
                'key' => 'renewal_whatsapp_enabled',
                'value' => '0',
                'type' => 'boolean',
                'group' => 'booking',
                'label_ar' => 'إرسال تذكيرات التجديد عبر واتساب أيضاً',
                'description' => 'عند تفعيلها: إشعارا انتهاء الاشتراك وتذكير اليوم الثالث يُرسَلان عبر واتساب أيضاً (فوق البريد)، باستخدام القالبين المعتمدين من ميتا. أبقِها معطّلة حتى تُعتمَد القوالب فعلياً وتُختبَر، وأوقفها فوراً دون نشر كود جديد إن ارتفعت التكلفة',
            ],
            [
                'key' => 'renewal_admin_alert_days',
                'value' => '7',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'تنبيه الإدارة بعدم تجديد الطالب بعد (يوم)',
                'description' => 'يصل كل الأدمنز إشعار وبريد إن لم يجدد الطالب خلال هذه المدة من انتهاء اشتراكه ولم يُتابَع بعد في صفحة "لم يجدّدوا". صفر: بلا تنبيه',
            ],
            [
                'key' => 'session_duration_minutes',
                'value' => '60',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'مدة الجلسة الافتراضية (دقيقة)',
                'description' => 'ثابتة لكل الجلسات — المعلم لا يتحكم بها عند إنشاء الجدول، فقط يوم/وقت البداية',
                'is_editable' => false,
            ],
            [
                'key' => 'reschedule_requires_admin',
                'value' => '0',
                'type' => 'boolean',
                'group' => 'booking',
                'label_ar' => 'كل طلبات تغيير الموعد تذهب للأدمن مباشرة',
                'description' => 'معطّل: الطرف الآخر (المعلم أو الطالب) يوافق على الموعد المقترح فيُطبَّق فوراً، ولا يصل للأدمن إلا ما رُفض أو لم يُرَد عليه خلال المهلة. مفعّل: كل الطلبات تنتظر قرار الأدمن',
            ],
            [
                'key' => 'reschedule_free_window_hours',
                'value' => '24',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'نافذة التغيير المرنة (ساعة) — السبب اختياري ضمنها',
            ],
            [
                'key' => 'reschedule_min_hours_ahead',
                'value' => '2',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'أقل مهلة بين الطلب والموعد الجديد (ساعة)',
                'description' => 'لا يستطيع الطالب أو المعلم اقتراح موعد جديد (تغيير موعد أو جلسة تعويضية) أقرب من هذه المدة من وقت إرسال الطلب، ليتسنى للطرف الآخر رؤية الطلب والاستعداد له. 0 = يكفي أن يكون الموعد في المستقبل',
            ],
            [
                'key' => 'reschedule_max_per_session',
                'value' => '1',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'أقصى عدد تغييرات مسموحة لكل جلسة',
            ],
            [
                'key' => 'counterparty_response_hours',
                'value' => '12',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'مهلة رد الطرف الآخر على اقتراح التغيير (ساعة)',
            ],
            [
                'key' => 'counterparty_cutoff_hours_before_session',
                'value' => '2',
                'type' => 'integer',
                'group' => 'booking',
                'label_ar' => 'آخر وقت لرد الطرف الآخر قبل الجلسة (ساعة)',
                'description' => 'مهلة رد الطرف الآخر تنتهي قبل موعد الجلسة بهذه المدة على الأقل، ثم يُحال الطلب للأدمن ليبقى له وقت يتصرف فيه. إن لم يبقَ للرد ساعة على الأقل يذهب الطلب للأدمن مباشرة',
            ],

            // ═══════ الحضور والغياب ═══════
            [
                'key' => 'advance_notice_hours',
                'value' => '6',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'أقل مهلة للإشعار المسبق بالغياب (ساعة)',
                'description' => 'إن أبلغ الطالب قبل هذه المدة أو أكثر، لا تُحتسب الجلسة من رصيده',
            ],
            [
                'key' => 'no_show_grace_minutes',
                'value' => '15',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'مهلة التذكير قبل تسجيل الغياب (دقيقة)',
            ],
            [
                'key' => 'no_show_final_minutes',
                'value' => '30',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'المدة النهائية لتسجيل الغياب (دقيقة)',
            ],
            [
                'key' => 'disconnect_grace_minutes',
                'value' => '10',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'مهلة العودة بعد انقطاع الاتصال (دقيقة)',
            ],
            [
                'key' => 'student_no_show_after_minutes',
                'value' => '20',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'مهلة دخول المعلم والطالب قبل اعتباره غائباً (دقيقة)',
                'description' => 'لم يدخل المعلم خلال هذه الدقائق من بداية الجلسة — غياب المعلم ولا مستحق له، ولو دخل بعدها. دخل المعلم في المهلة ولم يدخل أي طالب خلالها — غياب الطلاب ويُصرف للمعلم نسبة التعويض، ولو دخل طالب بعدها',
            ],
            [
                'key' => 'attendance_min_overlap_minutes',
                'value' => '10',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'أقل مدة التقاء المعلم بالطالب (دقيقة) — تقرير BBB',
                'description' => 'مراقبة فقط: التقى المعلم والطالب في الغرفة أقل من هذه المدة (اتفقا على الإلغاء) — يُعرض غياب المعلم في مراقبة تقرير BBB',
            ],
            [
                'key' => 'student_no_show_teacher_compensation_percent',
                'value' => '0',
                'type' => 'decimal',
                'group' => 'attendance',
                'label_ar' => 'نسبة تعويض المعلم عند غياب الطلاب (%)',
                'description' => 'دخل المعلم الجلسة ولم يدخلها أي طالب — يُصرف للمعلم هذه النسبة من قيمة الجلسة مرة واحدة بدل مستحقها، وتُخصم من عائد المنصة',
            ],
            [
                'key' => 'teacher_no_show_warning_threshold',
                'value' => '1',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'عدد الغيابات قبل التحذير التلقائي',
            ],
            [
                'key' => 'teacher_no_show_suspend_threshold',
                'value' => '3',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'عدد الغيابات قبل تعليق حساب المعلم',
            ],
            [
                'key' => 'session_reminder_minutes_before',
                'value' => '120',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'إرسال رابط الجلسة تلقائياً قبل موعدها بـ (دقيقة)',
                'description' => 'يُرسل للطالب والمعلم معاً عبر البريد فور دخول الجلسة ضمن هذه المهلة',
            ],
            [
                'key' => 'recording_lookup_window_days',
                'value' => '14',
                'type' => 'integer',
                'group' => 'attendance',
                'label_ar' => 'مدة البحث عن رابط تسجيل الجلسة بعد انتهائها (يوم)',
                'description' => 'الفحص الدوري يتوقف عن محاولة جلسة تجاوز عمرها هذه المدة دون رابط تسجيل',
            ],

            // ═══════ المحادثات ═══════
            [
                'key' => 'chat_unread_reminder_hours',
                'value' => '2',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'تذكير المعلم برسالة طالب لم يقرأها بعد (ساعة)',
                'description' => 'يصل المعلم/الداعم إشعار وبريد إن بقيت رسالة الطالب غير مقروءة هذه المدة (فتح المحادثة أو الرد يكفي). صفر: بلا تذكير',
            ],
            [
                'key' => 'chat_unread_admin_alert_hours',
                'value' => '6',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'تنبيه الإدارة بعدم قراءة المعلم لرسالة طالب بعد (ساعة)',
                'description' => 'يصل كل الأدمنز إشعار وبريد إن بقيت رسالة الطالب غير مقروءة هذه المدة (فتح المحادثة أو الرد يكفي). صفر: بلا تنبيه',
            ],
            [
                'key' => 'chat_quiet_hours_start',
                'value' => '22',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'بداية ساعات الهدوء الليلية للمحادثات (الساعة 0-23)',
                'description' => 'بتوقيت المعلم/الداعم: لا تُحسب ساعات الهدوء من مهلتي التذكير وتنبيه الإدارة عن الرسائل غير المقروءة. البداية = النهاية: بلا هدوء',
            ],
            [
                'key' => 'chat_quiet_hours_end',
                'value' => '8',
                'type' => 'integer',
                'group' => 'chat',
                'label_ar' => 'نهاية ساعات الهدوء الليلية للمحادثات (الساعة 0-23)',
                'description' => 'رسالة تصل ليلاً يبدأ عدّ مهلتها من هذه الساعة بتوقيت المعلم/الداعم',
            ],
            [
                'key' => 'chat_acknowledgement_phrases',
                'value' => 'شكرا, شكرا لك, شكرا جزيلا, الف شكر, مشكور, مشكوره, يعطيك العافية, الله يعطيك العافية, جزاك الله خير, جزاك الله خيرا, بارك الله فيك, الله يسلمك, تسلم, تسلمي, تمام, اوكي, حاضر, طيب, ماشي, ممتاز, وصلت, وصل, ان شاء الله, بإذن الله, ok, okay, thanks, thank you, thx',
                'type' => 'string',
                'group' => 'chat',
                'label_ar' => 'عبارات الشكر والتأكيد في المحادثات (مفصولة بفواصل)',
                'description' => 'رسالة الطالب المكوّنة من هذه العبارات وحدها (أو 3 كلمات فأقل) بلا علامة استفهام لا تُعدّ بانتظار قراءة المعلم، فلا يصل عنها تذكير ولا تنبيه للإدارة',
            ],

            // ═══════ التقييمات ═══════
            [
                'key' => 'review_window_days',
                'value' => '7',
                'type' => 'integer',
                'group' => 'reviews',
                'label_ar' => 'مهلة إرسال التقييم بعد الجلسة (يوم)',
            ],
            [
                'key' => 'review_edit_window_hours',
                'value' => '24',
                'type' => 'integer',
                'group' => 'reviews',
                'label_ar' => 'مهلة تعديل التقييم بعد إرساله (ساعة)',
            ],
            [
                'key' => 'review_prompt_delay_minutes',
                'value' => '15',
                'type' => 'integer',
                'group' => 'reviews',
                'label_ar' => 'مهلة إرسال طلب التقييم بعد انتهاء الجلسة (دقيقة)',
            ],
            [
                'key' => 'rating_window_reviews',
                'value' => '30',
                'type' => 'integer',
                'group' => 'reviews',
                'label_ar' => 'عدد المراجعات المعتمدة في حساب المتوسط',
            ],

            // ═══════ الباقات والصلاحية ═══════
            [
                'key' => 'package_expiry_grace_days',
                'value' => '14',
                'type' => 'integer',
                'group' => 'packages',
                'label_ar' => 'مهلة السماح بعد انتهاء صلاحية الباقة (يوم)',
            ],
            [
                'key' => 'package_expiry_warning_days',
                'value' => '7',
                'type' => 'integer',
                'group' => 'packages',
                'label_ar' => 'التنبيه قبل انتهاء الصلاحية بـ (يوم)',
            ],
            [
                'key' => 'low_sessions_alert_threshold',
                'value' => '2',
                'type' => 'integer',
                'group' => 'packages',
                'label_ar' => 'التنبيه عند تبقي عدد جلسات',
            ],
            [
                'key' => 'max_flexible_packages_per_teacher',
                'value' => '1',
                'type' => 'integer',
                'group' => 'packages',
                'label_ar' => 'أقصى عدد باقات حرة للمعلم',
                'description' => 'عدد الباقات الحرة (يختار الطالب فيها عدد جلساته) التي يستطيع المعلم إنشاءها — تُحسب المسودات وقيد المراجعة والمعتمدة، لا المرفوضة ولا المؤرشفة. صفر: لا باقات حرة',
            ],

            // ═══════ الحسابات ═══════
            [
                'key' => 'invitation_link_expiry_hours',
                'value' => '48',
                'type' => 'integer',
                'group' => 'accounts',
                'label_ar' => 'صلاحية رابط دعوة المعلم (ساعة)',
            ],
            [
                'key' => 'student_import_max_rows',
                'value' => '500',
                'type' => 'integer',
                'group' => 'accounts',
                'label_ar' => 'أقصى عدد صفوف في استيراد الطلاب',
            ],
            [
                'key' => 'teacher_import_max_rows',
                'value' => '500',
                'type' => 'integer',
                'group' => 'accounts',
                'label_ar' => 'أقصى عدد صفوف في استيراد المعلمين',
            ],
            [
                'key' => 'bulk_notification_stagger_seconds',
                'value' => '8',
                'type' => 'integer',
                'group' => 'accounts',
                'label_ar' => 'تأخير كل بريد ترحيب عن سابقه في الاستيراد الجماعي (ثانية)',
                'description' => 'يمنع دفع آلاف رسائل الترحيب دفعة واحدة عند استيراد كبير — يحمي حساب مزوّد البريد من إيقاف تلقائي بسبب نمط إرسال مفاجئ',
            ],

            // ═══════ خوارزمية الترتيب ═══════
            [
                'key' => 'ranking_weight_rating',
                'value' => '30',
                'type' => 'decimal',
                'group' => 'ranking',
                'label_ar' => 'وزن التقييم في ترتيب البحث (%)',
            ],
            [
                'key' => 'ranking_weight_completion',
                'value' => '25',
                'type' => 'decimal',
                'group' => 'ranking',
                'label_ar' => 'وزن معدل الإتمام (%)',
            ],
            [
                'key' => 'ranking_weight_response',
                'value' => '20',
                'type' => 'decimal',
                'group' => 'ranking',
                'label_ar' => 'وزن سرعة الرد (%)',
            ],
            [
                'key' => 'ranking_weight_profile',
                'value' => '15',
                'type' => 'decimal',
                'group' => 'ranking',
                'label_ar' => 'وزن اكتمال الملف (%)',
            ],
            [
                'key' => 'ranking_weight_recency',
                'value' => '10',
                'type' => 'decimal',
                'group' => 'ranking',
                'label_ar' => 'وزن حداثة المراجعات (%)',
            ],

            // ═══════ مهل الاستجابة SLA ═══════
            [
                'key' => 'sla_document_review_hours',
                'value' => '48',
                'type' => 'integer',
                'group' => 'sla',
                'label_ar' => 'مهلة مراجعة الوثائق (ساعة)',
            ],
            [
                'key' => 'sla_package_review_hours',
                'value' => '24',
                'type' => 'integer',
                'group' => 'sla',
                'label_ar' => 'مهلة مراجعة الباقة (ساعة)',
            ],
            [
                'key' => 'sla_reschedule_hours',
                'value' => '12',
                'type' => 'integer',
                'group' => 'sla',
                'label_ar' => 'مهلة الرد على طلب تغيير الموعد (ساعة)',
            ],
            [
                'key' => 'sla_cancellation_hours',
                'value' => '6',
                'type' => 'integer',
                'group' => 'sla',
                'label_ar' => 'مهلة الرد على طلب الإلغاء (ساعة)',
            ],
            [
                'key' => 'sla_complaint_hours',
                'value' => '24',
                'type' => 'integer',
                'group' => 'sla',
                'label_ar' => 'مهلة الرد على الشكوى (ساعة)',
            ],
            [
                'key' => 'objection_window_hours',
                'value' => '48',
                'type' => 'integer',
                'group' => 'sla',
                'label_ar' => 'مهلة اعتراض الطلاب على تغيير الجدول (ساعة)',
            ],

            // ═══════ التواصل ═══════
            [
                'key' => 'contact_email',
                'value' => 'taalam@t3allem.com',
                'type' => 'string',
                'group' => 'contact',
                'label_ar' => 'البريد الإلكتروني للتواصل',
                'description' => 'يظهر في صفحة تواصل معنا، الفوتر، وبيانات SEO الهيكلية (JSON-LD)',
            ],
            [
                'key' => 'contact_address',
                'value' => 'Sharjah Freezone',
                'type' => 'string',
                'group' => 'contact',
                'label_ar' => 'العنوان',
                'description' => 'يظهر في صفحة تواصل معنا وبيانات SEO الهيكلية (JSON-LD)',
            ],

            // ═══════ محتوى الصفحة الرئيسية ═══════
            [
                'key' => 'hero_slide_interval_seconds',
                'value' => '8',
                'type' => 'integer',
                'group' => 'content',
                'label_ar' => 'مدة عرض كل صورة بقسم الهيرو (بالثواني)',
                'description' => 'المدة التي تبقى فيها كل صورة ظاهرة بقسم الهيرو بالصفحة الرئيسية قبل الانتقال تلقائياً للتي تليها',
            ],
        ];

        foreach ($settings as $s) {
            DB::table('settings')->updateOrInsert(
                ['key' => $s['key']],
                array_merge($s, [
                    'is_editable' => $s['is_editable'] ?? true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
            );
        }
    }
}

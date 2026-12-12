<?php

use App\Exceptions\ReasonedValidationException;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // تطبيق API خالص بتوكن Sanctum: مسار مصادقة القنوات /api/broadcasting/auth بنفس
    // حارس بقية المسارات، لا جلسة web الافتراضية (لا كوكيز جلسة في هذا المشروع)
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            HandleCors::class,
        ]);

        $middleware->append(SecurityHeaders::class);

        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ValidationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(array_filter([
                    'status' => 'error',
                    'message' => 'حدث خطأ في التحقق من صحة البيانات',
                    'errors' => $e->errors(),
                    // سبب ثابت يبني عليه الفرونت تصرفاً — راجع ReasonedValidationException
                    'reason' => $e instanceof ReasonedValidationException ? $e->reason : null,
                ], fn ($value) => $value !== null), 422);
            }
        });

        $exceptions->render(function (AuthenticationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'يجب تسجيل الدخول للوصول إلى هذا المورد',
                ], 401);
            }
        });

        $exceptions->render(function (AuthorizationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'غير مصرح لك بتنفيذ هذا الإجراء',
                ], 403);
            }
        });

        $exceptions->render(function (ModelNotFoundException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'العنصر المطلوب غير موجود',
                ], 404);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'المسار المطلوب غير موجود',
                ], 404);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'عدد كبير جداً من الطلبات، حاول لاحقاً',
                ], 429);
            }
        });

        // فشل التواصل مع Stripe (مفتاح غير صالح، بطاقة مرفوضة، انقطاع اتصال...) كان
        // يصل غير معالَج فيظهر للمستخدم كخطأ 500 فارغ — يُسجَّل هنا بكامل تفاصيله
        // ويُرَدّ برسالة واضحة بدلاً من ذلك.
        $exceptions->render(function (ApiErrorException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                report($e);

                return response()->json([
                    'status' => 'error',
                    'message' => 'تعذّر الاتصال ببوابة الدفع حالياً، يرجى المحاولة لاحقاً',
                ], 502);
            }
        });
    })->create();

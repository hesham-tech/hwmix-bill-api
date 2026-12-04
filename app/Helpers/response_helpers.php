<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * ✅ إرجاع استجابة ناجحة
 */
if (!function_exists('api_success')) {
    function api_success($data = [], string $message = 'تم بنجاح', int $code = 200): JsonResponse
    {
        $response = [
            'status' => true,
            'message' => $message,
            'data' => [],
        ];

        // ✅ إضافة سياق المستخدم الموثق (الرصيد المحدث للشركة النشطة)
        if (auth()->check()) {
            $user = auth()->user();
            $companyId = $user->active_company_id ?? $user->company_id;
            
            $isStaff = false;
            if ($companyId) {
                try {
                    $isStaff = $user->hasCapability('is_internal', $companyId);
                } catch (\Throwable $e) {
                    $isStaff = false;
                }
            }
            
            $balance = $isStaff ? $user->active_branch_balance : $user->balance;

            $response['auth'] = [
                'user' => [
                    'id' => $user->id,
                    'balance' => (float) $balance,
                ]
            ];
        }

        // ✅ إذا كانت البيانات Paginator عادي (للبجينيشن)
        if ($data instanceof AbstractPaginator) {
            $response['data'] = $data->items();
            $response['total'] = $data->total(); // مهم لـ v-data-table-server

            // ✅ إضافة بيانات الترقيم القياسية
            $response['meta'] = [
                'current_page' => $data->currentPage(),
                'last_page' => $data->lastPage(),
                'per_page' => $data->perPage(),
                'total' => $data->total(),
                'from' => $data->firstItem(),
                'to' => $data->lastItem(),
            ];

            // ✅ إضافة روابط التنقل القياسية
            $response['links'] = [
                'first' => $data->url(1),
                'last' => $data->url($data->lastPage()),
                'prev' => $data->previousPageUrl(),
                'next' => $data->nextPageUrl(),
            ];

            return response()->json($response, $code);
        }

        // ✅ إذا كانت ResourceCollection (قد تكون مع Pagination)
        if ($data instanceof ResourceCollection) {
            $original = $data->resource;

            if ($original instanceof AbstractPaginator) {
                $response['data'] = $data->collection;
                $response['total'] = $original->total();

                // ✅ إضافة بيانات الترقيم القياسية من البجينيشن الأصلي
                $response['meta'] = [
                    'current_page' => $original->currentPage(),
                    'last_page' => $original->lastPage(),
                    'per_page' => $original->perPage(),
                    'total' => $original->total(),
                    'from' => $original->firstItem(),
                    'to' => $original->lastItem(),
                ];

                // ✅ إضافة روابط التنقل من البجينيشن الأصلي
                $response['links'] = [
                    'first' => $original->url(1),
                    'last' => $original->url($original->lastPage()),
                    'prev' => $original->previousPageUrl(),
                    'next' => $original->nextPageUrl(),
                ];
            } else {
                $response['data'] = $data->collection;
                $response['total'] = $data->count();
            }

            return response()->json($response, $code);
        }

        // ✅ إذا كانت JsonResource (عنصر واحد)
        if ($data instanceof JsonResource) {
            $response['data'] = $data;
            return response()->json($response, $code);
        }

        // ✅ لو Array أو Collection عادية
        if (is_array($data) || $data instanceof \Illuminate\Support\Collection) {
            $response['data'] = $data;
            $response['total'] = is_countable($data) ? count($data) : 0;
            return response()->json($response, $code);
        }

        // ✅ لو نوع غير متوقع
        $response['data'] = $data;
        return response()->json($response, $code);
    }
}
/**
 * ❌ إرجاع استجابة خطأ منطقي أو تحقق
 */
if (!function_exists('api_error')) {
    function api_error(string $message = 'حدث خطأ ما', array $errors = [], int $code = 400): JsonResponse
    {
        $requestId = \App\Support\SafeDiagnostics::write('error_response', $code);

        return response()->json([
            'status' => false,
            'message' => $code >= 500 ? 'حدث خطأ غير متوقع في الخادم.' : \App\Support\SensitiveData::text($message),
            'errors' => $code >= 500 ? [] : \App\Support\SensitiveData::redact($errors),
            'request_id' => $requestId,
        ], $code);
    }
}

/**
 * 💥 إرجاع استجابة في حالة Exception
 */
if (!function_exists('api_exception')) {
    function api_exception(Throwable $e, int $code = 500, string $message = null): JsonResponse
    {
        $errors=[];$userMessage='حدث خطأ غير متوقع في الخادم.';
        if($e instanceof ValidationException){$code=422;$userMessage='خطأ في التحقق من البيانات';$errors=\App\Support\SensitiveData::validationErrors($e->errors());}
        elseif($e instanceof \Illuminate\Auth\AuthenticationException){$code=401;$userMessage='غير مصرح - يرجى تسجيل الدخول.';}
        elseif($e instanceof ModelNotFoundException){$code=404;$userMessage='السجل غير موجود.';}
        elseif($e instanceof \Illuminate\Auth\Access\AuthorizationException || $e instanceof \Spatie\Permission\Exceptions\UnauthorizedException || $e instanceof \Spatie\Permission\Exceptions\PermissionDoesNotExist){$code=403;$userMessage='ليس لديك صلاحية لإجراء هذه العملية.';}
        elseif($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface){
            $code=$e->getStatusCode();$userMessage=match($code){403=>'ليس لديك صلاحية لإجراء هذه العملية.',404=>'السجل غير موجود.',413=>'حجم الطلب أكبر من الحد المسموح.',429=>'محاولات كثيرة، يرجى الانتظار.',default=>'تعذر إكمال الطلب.'};
        }
        elseif($e instanceof \InvalidArgumentException || $e instanceof \DomainException){$code=400;$userMessage=\App\Support\SensitiveData::text($e->getMessage());}
        elseif($e instanceof \Illuminate\Database\UniqueConstraintViolationException || ($e instanceof \Illuminate\Database\QueryException && (string)($e->errorInfo[1]??'')==='1062')){$code=409;$userMessage='هذا السجل موجود بالفعل أو يتعارض مع بيانات مسجلة مسبقًا.';}
        elseif($e instanceof \Illuminate\Database\QueryException){$userMessage='حدث خطأ في قاعدة البيانات أثناء معالجة الطلب.';}
        $requestId=\App\Support\SafeDiagnostics::write('exception_response',$code,$e);
        $response=['status'=>false,'message'=>$userMessage,'request_id'=>$requestId];
        if($code===422)$response['errors']=$errors;
        $headers=['X-Request-ID'=>$requestId];
        if($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && isset($e->getHeaders()['Retry-After']))$headers['Retry-After']=$e->getHeaders()['Retry-After'];
        return response()->json($response,$code,$headers);
    }
}

/**
 * 🛑 استجابة: لم يتم العثور على المورد
 */
if (!function_exists('api_not_found')) {
    function api_not_found(string $message = 'المورد غير موجود'): JsonResponse
    {
        return api_error($message, [], 404);
    }
}

/**
 * 🔐 استجابة: غير مصرح
 */
if (!function_exists('api_unauthorized')) {
    function api_unauthorized(string $message = 'غير مصرح بالدخول'): JsonResponse
    {
        return api_error($message, [], 401);
    }
}

/**
 * 🚫 استجابة: ممنوع الوصول
 */
if (!function_exists('api_forbidden')) {
    function api_forbidden(string $message = 'ممنوع الوصول لهذا المورد'): JsonResponse
    {
        return api_error($message, [], 403);
    }
}

/**
 * 📭 استجابة: لا يوجد بيانات
 */
if (!function_exists('api_no_content')) {
    function api_no_content(string $message = 'لا توجد بيانات'): JsonResponse
    {
        return api_error($message, [], 204);
    }
}

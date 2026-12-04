<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use App\Support\{ErrorReportPolicy,SafeDiagnostics};
final class StoreErrorReportRequest extends FormRequest
{
    public function authorize(): bool{return true;}
    protected function prepareForValidation(): void
    {
        try{$this->merge(['payload'=>ErrorReportPolicy::payload($this->input('payload'))]);}
        catch(\InvalidArgumentException $e){throw new HttpResponseException(new JsonResponse(['message'=>'بيانات التشخيص غير صالحة أو أكبر من الحد المسموح.','request_id'=>SafeDiagnostics::id($this)],422));}
    }
    public function rules(): array
    {
        return ['message'=>'required|string|max:2000','type'=>'nullable|in:error,warning,crash,feedback,suggestion',
            'stack_trace'=>'nullable|string|max:10000','url'=>'nullable|string|max:2048','browser'=>'nullable|string|max:120',
            'os'=>'nullable|string|max:120','user_notes'=>'nullable|string|max:2000','severity'=>'nullable|in:low,medium,high,critical',
            'payload'=>'nullable|array','screenshot'=>'nullable|file|image|mimes:jpeg,png|max:1024|dimensions:max_width=2000,max_height=2000'];
    }
    public function withValidator($validator): void
    {
        $validator->after(function($validator){$file=$this->file('screenshot');if(!($file instanceof \Illuminate\Http\UploadedFile)||$validator->errors()->has('screenshot')||!$file->isValid())return;
            $size=@getimagesize($file->getRealPath());if(!$size||$size[0]*$size[1]>ErrorReportPolicy::MAX_PIXELS)$validator->errors()->add('screenshot','الصورة أكبر من مليوني بكسل أو غير صالحة.');});
    }
    protected function failedValidation(Validator $validator): void
    {
        SafeDiagnostics::write('error_report_validation',422);
        throw new HttpResponseException(new JsonResponse(['message'=>'بيانات التقرير غير صالحة.','errors'=>$validator->errors(),'request_id'=>SafeDiagnostics::id($this)],422));
    }
}

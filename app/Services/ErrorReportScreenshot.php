<?php
namespace App\Services;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Support\ErrorReportPolicy;
final class ErrorReportScreenshot
{
    public function store(UploadedFile $file): string
    {
        $size=@getimagesize($file->getRealPath());
        if(!$file->isValid()||$file->getSize()>ErrorReportPolicy::MAX_FILE||!$size||$size[0]*$size[1]>ErrorReportPolicy::MAX_PIXELS||!in_array($size['mime']??'',['image/jpeg','image/png'],true))throw new \InvalidArgumentException('Invalid screenshot.');
        if(!function_exists('imagecreatefromstring'))throw new \RuntimeException('Image processing unavailable.');
        $image=@imagecreatefromstring(file_get_contents($file->getRealPath()));
        if(!$image)throw new \InvalidArgumentException('Invalid screenshot.');
        $canvas=imagecreatetruecolor($size[0],$size[1]);
        try{
            imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255));imagecopy($canvas,$image,0,0,0,0,$size[0],$size[1]);
            ob_start();try{$ok=imagejpeg($canvas,null,85);$bytes=ob_get_contents();}finally{ob_end_clean();}
            if(!$ok||!is_string($bytes)||strlen($bytes)>ErrorReportPolicy::MAX_FILE)throw new \InvalidArgumentException('Screenshot exceeds processed size.');
        }finally{imagedestroy($canvas);imagedestroy($image);}
        $path='error_reports/'.Str::uuid().'.jpg';
        $disk=Storage::disk('local');
        try{if(!$disk->put($path,$bytes,['visibility'=>'private']))throw new \RuntimeException('Screenshot storage unavailable.');}
        catch(\Throwable $e){
            try{$disk->delete($path);}catch(\Throwable $cleanup){\App\Support\SafeDiagnostics::write('error_report_cleanup_failed',503,$cleanup);}
            throw new \RuntimeException('Screenshot storage unavailable.');
        }
        return 'private:'.$path;
    }
    public function remove(?string $marker): void
    {
        $path=self::path($marker);if($path && !Storage::disk('local')->delete($path))throw new \RuntimeException('Screenshot cleanup unavailable.');
    }
    public static function path(?string $marker): ?string
    {
        return $marker && preg_match('/^private:(error_reports\/[a-f0-9-]{36}\.jpg)$/D',$marker,$m)?$m[1]:null;
    }
}

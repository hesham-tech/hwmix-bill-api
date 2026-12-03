<?php
namespace Modules\AiPlatform\Services\Security;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\IpUtils;
use GuzzleHttp\Handler\CurlHandler;

/** Only shipped provider endpoints may receive credentials. No arbitrary custom host. */
final class ProviderHttp
{
    public const BASES=[
        'openai'=>'https://api.openai.com/v1',
        'groq'=>'https://api.groq.com/openai/v1',
        'gemini'=>'https://generativelanguage.googleapis.com',
    ];
    public static function base(string $provider, ?string $base=null): string
    {
        $allowed=self::BASES[$provider] ?? null;
        if(!$allowed || ($base!==null && $base!=='' && rtrim($base,'/')!==$allowed))throw new \InvalidArgumentException('AI destination is not approved.');
        return $allowed;
    }
    public const DRIVERS=[
        'openai'=>\Modules\AiPlatform\Drivers\OpenAiDriver::class,
        'groq'=>\Modules\AiPlatform\Drivers\GroqDriver::class,
        'gemini'=>\Modules\AiPlatform\Drivers\GeminiDriver::class,
    ];
    public static function providerBase($provider): string
    {
        if(!$provider || !isset(self::DRIVERS[$provider->key]) || ltrim((string)$provider->driver_class,'\\')!==self::DRIVERS[$provider->key])
            throw new \InvalidArgumentException('AI provider and driver are not approved.');
        return self::base($provider->key,$provider->base_url);
    }
    public static function accountBase($account, $driver): string
    {
        self::providerBase($account->provider);
        if(get_class($driver)!==self::DRIVERS[$account->provider->key] || $driver->getName()!==$account->provider->key)
            throw new \InvalidArgumentException('AI provider and driver do not match.');
        return self::base($account->provider->key,$account->custom_base_url ?: $account->provider->base_url);
    }
    public function client(string $provider, ?string $base=null): PendingRequest
    {
        $base=self::base($provider,$base);$host=parse_url($base,PHP_URL_HOST);
        $ips=app(ProviderDnsResolver::class)->addresses($host);
        if(!$ips)throw new \RuntimeException('AI destination DNS unavailable.');
        foreach($ips as $ip)if(!self::publicAddress($ip))throw new \RuntimeException('AI destination address is not public.');
        if(!extension_loaded('curl'))throw new \RuntimeException('AI secure transport unavailable.');
        $ip=$ips[0];if(str_contains($ip,':'))$ip='['.$ip.']';
        return Http::withOptions([
            'allow_redirects'=>false,'proxy'=>'','verify'=>true,'connect_timeout'=>5,'timeout'=>30,'read_timeout'=>30,
            'curl'=>[CURLOPT_RESOLVE=>[$host.':443:'.$ip],CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS],
        ])->setHandler(new CurlHandler());
    }
    public static function publicAddress(string $ip): bool
    {
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return false;
        if(str_contains($ip,':'))return IpUtils::checkIp($ip,'2000::/3') && !IpUtils::checkIp($ip,['2001::/23','2001:db8::/32','2002::/16','3fff::/20']);
        return !IpUtils::checkIp($ip,['168.63.129.16/32','0.0.0.0/8','100.64.0.0/10','169.254.0.0/16','192.0.0.0/24','192.0.2.0/24','192.168.0.0/16','198.18.0.0/15','198.51.100.0/24','203.0.113.0/24','224.0.0.0/4','240.0.0.0/4']);
    }
}

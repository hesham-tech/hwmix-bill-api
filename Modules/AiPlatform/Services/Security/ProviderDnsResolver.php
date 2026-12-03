<?php
namespace Modules\AiPlatform\Services\Security;
class ProviderDnsResolver
{
    public function addresses(string $host): array
    {
        $records=dns_get_record($host,DNS_A|DNS_AAAA);
        if($records===false)throw new \RuntimeException('AI destination DNS unavailable.');
        $ips=[];
        foreach($records as $record){if(isset($record['ip']))$ips[]=$record['ip'];if(isset($record['ipv6']))$ips[]=$record['ipv6'];}
        return array_values(array_unique($ips));
    }
}

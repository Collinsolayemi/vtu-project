<?php
namespace Adildata;

use RuntimeException;

final class StoreProviders
{
    public function __construct(private array $options = []) {}

    private function exchange(string $service,string $path,array $headers,?array $body=null): ?array
    {
        $hosts=['flutterwave'=>'https://api.flutterwave.com','places'=>'https://places.googleapis.com',
            'geo'=>'https://maps.googleapis.com','routes'=>'https://routes.googleapis.com',
            'sms'=>$this->options['termii_host'] ?? 'https://api.termii.com'];
        $base=$hosts[$service];
        if ($service==='sms' && !preg_match('~^https://(?:[a-z0-9-]+\.)+termii\.com$~D',$base)) throw new RuntimeException('Configure a valid Termii API host.',503);
        $test=rtrim($this->options['test_url'] ?? '','/');
        if (($this->options['local'] ?? false) && preg_match('~^http://(?:localhost|127\.0\.0\.1):[0-9]{1,5}$~D',$test)) $base=$test;
        $ch=curl_init($base.$path);
        $settings=[CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json',...$headers],CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>10];
        if (!empty($this->options['ca'])) $settings[CURLOPT_CAINFO]=$this->options['ca'];
        if ($body!==null) {
            $settings[CURLOPT_POST]=true;
            $settings[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($ch,$settings);
        $raw=curl_exec($ch);
        $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json=is_string($raw)?json_decode($raw,true):null;
        return $code>=200&&$code<300&&is_array($json)?$json:null;
    }

    public function mapsEnabled(): bool { return !empty($this->options['maps_key']); }
    public function smsEnabled(): bool { return !empty($this->options['sms_key'])&&!empty($this->options['sms_sender']); }

    public function maps(string $action,array $input): array
    {
        if (!$this->mapsEnabled()) throw new RuntimeException('Address lookup is not configured.',503);
        $key=$this->options['maps_key'];
        $headers=['X-Goog-Api-Key: '.$key];
        if ($action==='search') {
            $q=ServiceLedger::text($input['q'] ?? null,'address search',150);
            if (strlen($q)<3) throw new RuntimeException('Enter at least three characters.',400);
            $request=['input'=>$q,'includedRegionCodes'=>['ng']];
            if ($point=StoreExperience::coordinates($input)) {
                $request['locationBias']=['circle'=>['center'=>$point,'radius'=>25000]];
            }
            $reply=$this->exchange('places','/v1/places:autocomplete',[...$headers,'X-Goog-FieldMask: suggestions.placePrediction.placeId,suggestions.placePrediction.text.text'],$request);
            if ($reply===null) throw new RuntimeException('Address search is unavailable.',503);
            $places=[];
            foreach ($reply['suggestions'] ?? [] as $item) if (isset($item['placePrediction'])) {
                $p=$item['placePrediction'];$places[]=['place_id'=>$p['placeId'],'address'=>$p['text']['text']];
            }
            return ['suggestions'=>$places];
        }
        if ($action==='details') {
            $id=ServiceLedger::text($input['place_id'] ?? null,'place ID',255);
            $reply=$this->exchange('places','/v1/places/'.rawurlencode($id),[...$headers,'X-Goog-FieldMask: formattedAddress,location,addressComponents']);
            if (!$reply) throw new RuntimeException('Address details are unavailable.',503);
            return $this->normalizeAddress($reply['formattedAddress'] ?? '',$reply['location'] ?? [],$reply['addressComponents'] ?? []);
        }
        $p=StoreExperience::coordinates($input);
        if (!$p) throw new RuntimeException('Enter coordinates.',400);
        $reply=$this->exchange('geo','/maps/api/geocode/json?'.http_build_query(['latlng'=>$p['latitude'].','.$p['longitude'],'key'=>$key]),[]);
        if (($reply['status'] ?? '')==='ZERO_RESULTS') throw new RuntimeException('No address found.',404);
        $row=$reply['results'][0] ?? null;
        if (($reply['status'] ?? '')!=='OK'||!$row) throw new RuntimeException('Address lookup is unavailable.',503);
        return $this->normalizeAddress($row['formatted_address'],$p,$row['address_components'] ?? []);
    }

    private function normalizeAddress(string $address,array $point,array $components): array
    {
        $fields=[];
        foreach ($components as $component) foreach ($component['types'] ?? [] as $type) {
            $fields[$type]=$component['longText'] ?? $component['long_name'] ?? '';
            if ($type==='country') $fields['country_code']=$component['shortText'] ?? $component['short_name'] ?? '';
        }
        if (($fields['country_code'] ?? '')!=='NG') throw new RuntimeException('Use an address in Nigeria.',422);
        $coords=StoreExperience::coordinates($point);
        if ($address===''||!$coords) throw new RuntimeException('Address details are unavailable.',503);
        return ['address'=>$address,'city'=>$fields['locality'] ?? $fields['administrative_area_level_2'] ?? '',
            'state'=>$fields['administrative_area_level_1'] ?? '',
            'location_proof'=>$this->proof($address,$coords)]+$coords;
    }

    private function proof(string $address,array $point): string
    {
        return hash_hmac('sha256',json_encode(['adildata-store-location',trim($address),$point],JSON_THROW_ON_ERROR),$this->options['maps_key']);
    }

    public function confirmAddress(array $input): void
    {
        $point=StoreExperience::coordinates($input);
        if ($point===null) return;
        $proof=$input['location_proof'] ?? '';
        if (!$this->mapsEnabled()||!is_string($proof)||!hash_equals($this->proof($input['address'],$point),$proof)) {
            throw new RuntimeException('Confirm this address through address lookup before using its coordinates.',422);
        }
    }

    public function route(array $from,array $to): array
    {
        if (!$this->mapsEnabled()) throw new RuntimeException('Road routing is not configured.',503);
        $waypoint=fn($p)=>['location'=>['latLng'=>$p]];
        $result=$this->exchange('routes','/directions/v2:computeRoutes',['X-Goog-Api-Key: '.$this->options['maps_key'],
            'X-Goog-FieldMask: routes.duration,routes.distanceMeters'],['origin'=>$waypoint($from),'destination'=>$waypoint($to),
            'travelMode'=>'DRIVE','routingPreference'=>'TRAFFIC_AWARE']);
        $r=$result['routes'][0] ?? [];
        if (!is_int($r['distanceMeters'] ?? null) || $r['distanceMeters']<0 || $r['distanceMeters']>2000000
            || !preg_match('/^\d+(?:\.\d+)?s$/D',$r['duration'] ?? '')) throw new RuntimeException('No delivery route is available for this address.',422);
        return ['distance_meters'=>$r['distanceMeters'],'travel_minutes'=>(int)ceil((float)rtrim($r['duration'],'s')/60)];
    }

    public function sms(string $phone,string $text): ?string
    {
        if (!$this->smsEnabled()) throw new RuntimeException('Recipient SMS is not configured.',503);
        $reply=$this->exchange('sms','/api/sms/send',[],['to'=>'234'.substr($phone,1),'from'=>$this->options['sms_sender'],
            'sms'=>$text,'type'=>'plain','channel'=>'generic','api_key'=>$this->options['sms_key']]);
        $id=$reply['message_id'] ?? null;
        return is_string($id)&&$id!=='' ? substr($id,0,150) : null;
    }

    public function paymentEnabled(string $method): bool
    {
        $key=$this->options['payment_key'] ?? '';
        $test=($this->options['local'] ?? false)&&preg_match('~^http://(?:localhost|127\.0\.0\.1):[0-9]{1,5}$~D',$this->options['test_url'] ?? '');
        $redirect=$this->options['payment_redirect'] ?? '';
        return $key!=='' && !preg_match('/\s/',$key)
            && (!($this->options['local'] ?? false) || $test || str_starts_with($key,'FLWSECK_TEST'))
            && ($method!=='card' || (filter_var($redirect,FILTER_VALIDATE_URL)&&parse_url($redirect,PHP_URL_SCHEME)==='https'));
    }

    private function flutter(string $path,?array $payload=null): ?array
    {
        $response=$this->exchange('flutterwave','/v3/'.$path,['Authorization: Bearer '.$this->options['payment_key']],$payload);
        return ($response['status'] ?? '')==='success'&&is_array($response['data'] ?? null)?$response['data']:null;
    }

    public function payment(string $method,string $ref,string $amount,string $email,string $name,string $phone): ?array
    {
        if ($method==='bank_transfer') {
            [$first,$last]=array_pad(preg_split('/\s+/',$name,2),2,'Customer');
            return $this->flutter('virtual-account-numbers',['email'=>$email,'amount'=>(float)$amount,'tx_ref'=>$ref,
                'phonenumber'=>$phone,'firstname'=>$first,'lastname'=>$last,'narration'=>'ADILDATA order','is_permanent'=>false]);
        }
        return $this->flutter('payments',['tx_ref'=>$ref,'amount'=>(float)$amount,'currency'=>'NGN','redirect_url'=>$this->options['payment_redirect'],
            'payment_options'=>'card','customer'=>['email'=>$email,'name'=>$name,'phonenumber'=>$phone],
            'customizations'=>['title'=>'ADILDATA order']]);
    }

    public function accountLabel(): ?string
    {
        $label=trim($this->options['bank_account_name'] ?? '');
        return $label===''?null:$label;
    }

    public function verifyPayment(string $ref,?string $id): ?array
    {
        if (!$this->paymentEnabled('bank_transfer')) throw new RuntimeException('Payment verification is not configured.',503);
        if ($id!==null&&!preg_match('/^\d{1,20}$/D',$id)) throw new RuntimeException('Use a valid provider transaction ID.',400);
        return $this->flutter($id===null?'transactions/verify_by_reference?'.http_build_query(['tx_ref'=>$ref]):'transactions/'.rawurlencode($id).'/verify');
    }

    public function authentic(string $payload,string $signature,string $legacy): bool
    {
        $secret=$this->options['webhook_secret'] ?? '';
        if ($secret==='') return false;
        return $signature!=='' ? hash_equals(base64_encode(hash_hmac('sha256',$payload,$secret,true)),$signature)
            : ($legacy!==''&&hash_equals($secret,$legacy));
    }
}

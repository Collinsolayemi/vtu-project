<?php
namespace Adildata;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
require_once __DIR__.'/DojahNinDocument.php';
final class NinSlipData {
    public const PRICE_KEYS = [
        'regular' => 'nin_search_regular_price',
        'improved' => 'nin_search_improve_price',
        'premium' => 'nin_search_premium_price',
        'basic' => 'nin_search_basic_price',
    ];

    public static function canonicalType(string $type): string {
        $type = strtolower(trim($type));
        return $type === 'standard' ? 'basic' : $type;
    }

    public static function providerPath(string $type): string {
        return self::canonicalType($type) === 'basic' ? '/v1/kyc/nin' : '/v1/kyc/nin/nin_slip';
    }

    public static function typeFromLabel(string $label): string {
        $normalized = strtolower(trim($label));
        return [
            'basic nin slip' => 'basic',
            'basic' => 'basic',
            'standard nin slip' => 'basic',
            'standard' => 'basic',
            'regular nin slip' => 'regular',
            'regular' => 'regular',
            'improved nin slip' => 'improved',
            'improved' => 'improved',
            'premium nin slip' => 'premium',
            'premium' => 'premium',
        ][$normalized] ?? '';
    }

    public static function normalize(array $entity,string $slipType,string $nin,callable $qr): array {
        $slipType = self::canonicalType($slipType);
        if (!isset(self::PRICE_KEYS[$slipType])) throw new RuntimeException('Invalid NIN slip type.',400);
        $text=function(array $names) use($entity): string { foreach($names as $n) if(isset($entity[$n]) && is_scalar($entity[$n]) && trim((string)$entity[$n])!=='') return trim((string)$entity[$n]); return ''; };
        $returned=$text(['nin','NIN']);
        if(!DojahNinDocument::matchesNin($returned,$nin)) throw new RuntimeException('The provider returned an unexpected identity record.',502);
        $first=$text(['first_name','firstname','firstName']); $last=$text(['last_name','lastname','surname','lastName']); $middle=$text(['middle_name','middlename','middleName']);
        $gender=$text(['gender','sex']); $gender=['m'=>'Male','male'=>'Male','f'=>'Female','female'=>'Female'][strtolower($gender)]??$gender;
        if($gender!==''&&!in_array($gender,['Male','Female'],true))throw new RuntimeException('The provider returned incomplete NIN slip data. Your wallet was refunded.',502);
        $address=$text(['residence_address_line_1','residenceAddress','residential_address','residence_AdressLine1','residence_adressline','residence_address','residence_address_line1','address']);
        $r=['kind'=>'nin','variant'=>$slipType,'slip_type'=>$slipType,'type'=>ucfirst($slipType).' NIN Slip','nin'=>$nin,'first_name'=>$first,'middle_name'=>$middle,'last_name'=>$last,'full_name'=>$text(['full_name','fullname','fullName'])?:trim(implode(' ',array_filter([$first,$middle,$last]))),'gender'=>$gender,'date_of_birth'=>$text(['date_of_birth','dateOfBirth','birthdate','dob']),'phone_number'=>$text(['phone_number1','phone_number','phoneNumber','mobile','telephoneno']),'photo'=>$text(['photo','image','photograph']),'email'=>$text(['email']),'address'=>$address,'residence_adressline'=>$address,'residence_lga'=>$text(['lgaOfResidence','residence_lga','residenceLga','lga_of_residence']),'residence_state'=>$text(['stateOfResidence','residence_state','residenceState','state_of_residence']),'tracking_id'=>$text(['tracking_id','trackingId','trackingid','trackingID']),'signature'=>$text(['signature']),'nationality'=>$text(['nationality','nationality_name']),'birth_state'=>$text(['birth_state','birthstate']),'birth_lga'=>$text(['birth_lga','birthlga']),'state_of_origin'=>$text(['state_of_origin','stateOfOrigin','self_origin_state']),'lga_of_origin'=>$text(['lga_of_origin','lgaOfOrigin','self_origin_lga']),'marital_status'=>$text(['marital_status','maritalstatus'])];
        $required=['nin','first_name','last_name','date_of_birth'];
        if(!in_array($slipType,['improved','regular'],true))$required=array_merge($required,['photo','gender']);
        foreach($required as $field){
            if($r[$field]===''){
                error_log(sprintf('[ADILDATA_NIN] Incomplete %s NIN slip: missing=%s keys=%s', $slipType, $field, implode(',', array_keys($entity))));
                throw new RuntimeException('The provider returned incomplete NIN slip data. Your wallet was refunded.',502);
            }
        }
        if ($slipType !== 'basic') {
            $r += DojahNinDocument::fromEntity($entity);
            $r['qr_data']=array_intersect_key($r,array_flip(['nin','first_name','middle_name','last_name','date_of_birth','gender','tracking_id','residence_adressline','residence_lga','residence_state']));
            $r['qrcode']=$qr(json_encode($r['qr_data'],JSON_THROW_ON_ERROR));
            $r['qr_source']='backend';
        }
        $r['issued_at']=(new DateTimeImmutable('now',new DateTimeZone('Africa/Lagos')))->format(DATE_ATOM);
        return $r;
    }
}

<?php
namespace Adildata;
use RuntimeException;
final class DojahNinDocument {
    public static function matchesNin(string $returned,string $nin):bool {
        $returned=preg_replace('/[\s-]/','',$returned);
        if($returned===''||$returned===$nin)return true;
        if(!preg_match('/^[0-9*xX]{11}$/D',$returned)||strlen(preg_replace('/[^0-9]/','',$returned))<4)return false;
        return preg_match('/^'.str_replace(['*','x','X'],'[0-9]',$returned).'$/D',$nin)===1;
    }
    public static function bytes(string $encoded):string {
        if(strlen($encoded)>15*1024*1024)throw new RuntimeException('The provider PDF exceeds the download limit.',422);
        $encoded=preg_replace('~^data:application/pdf;base64,~i','',trim($encoded));
        $bytes=base64_decode(preg_replace('/\s+/','',$encoded),true);
        if ($bytes === false || strlen($bytes) < 64 || strncmp($bytes, '%PDF-', 5) !== 0
            || !preg_match('/startxref\s+(\d+)\s+%%EOF[\s\x00]*\z/', substr($bytes, -4096), $xref)) {
            throw new RuntimeException('The saved provider document is not a valid PDF.', 422);
        }
        $offset = (int) $xref[1];
        // The final offset must point to a cross-reference table or a cross-reference stream.
        $section = $offset > 0 && $offset < strlen($bytes) ? substr($bytes, $offset) : '';
        if (!preg_match('/\Axref\s+\d+\s+\d+\s+\d{10}\s+\d{5}\s+[fn]\b/', $section)
            && !preg_match('~\A\d+\s+\d+\s+obj\s*<<(?:.(?!endobj))*?/Type\s*/XRef\b~s', substr($section, 0, 8192))) {
            throw new RuntimeException('The saved provider document has a damaged PDF index.', 422);
        }
        return $bytes;
    }
    public static function fromEntity(array $entity):array {
        if(!is_string($entity['nin_id']??null)||trim($entity['nin_id'])==='')throw new RuntimeException('Dojah did not return the original NIN PDF. Your wallet was refunded.',502);
        try{$bytes=self::bytes($entity['nin_id']);}catch(RuntimeException $e){throw new RuntimeException('Dojah returned an invalid original NIN PDF. Your wallet was refunded.',502);}
        return ['nin_id'=>base64_encode($bytes),'document_source'=>'dojah','document_sha256'=>hash('sha256',$bytes),'document_mime_type'=>'application/pdf'];
    }
}

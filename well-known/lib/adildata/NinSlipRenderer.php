<?php
namespace Adildata;
use RuntimeException;
require_once __DIR__.'/DojahNinDocument.php';
require_once __DIR__.'/NinSlipData.php';
require_once __DIR__.'/QrImage.php';
final class NinSlipRenderer {
    public static function image(string $photo):string {
        $encoded=preg_replace('~^data:image/(?:jpe?g|png);base64,\s*~i','',trim($photo));$bytes=base64_decode($encoded,true);$info=$bytes!==false?@getimagesizefromstring($bytes):false;
        if(!$info||!in_array($info['mime']??'',['image/jpeg','image/png'],true))throw new RuntimeException('The saved slip photo is not a supported image.',422);
        return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
    }
    private static function type(array $d):string {
        $raw=trim((string)($d['slip_type']??''));
        $type=NinSlipData::canonicalType($raw!==''?$raw:NinSlipData::typeFromLabel((string)($d['type']??'')));
        if(!isset(NinSlipData::PRICE_KEYS[$type]))throw new RuntimeException('This record is not a supported NIN slip.',422);return $type;
    }
    public static function html(array $d):string {
        $title=ucfirst(self::type($d)).' NIN Slip';$pdf=self::pdf($d);
        return '<!doctype html><html lang="en"><head><meta charset="UTF-8"><title>'.$title.'</title><style>body{margin:0;font:15px Arial;background:#f1f4f2}iframe{display:block;border:0;width:100%;height:90vh}.slip-controls{padding:16px;background:white}.slip-controls a{margin-right:12px}</style></head><body><iframe title="'.$title.'" src="data:application/pdf;base64,'.base64_encode($pdf).'"></iframe></body></html>';
    }
    public static function pdf(array $d,bool $original=false):string {
        $type=self::type($d);
        if($original){
            if(empty($d['nin_id']))throw new RuntimeException('The provider original was not saved for this older lookup.',409);
            return DojahNinDocument::bytes($d['nin_id']);
        }
        if(!class_exists(\Dompdf\Cpdf::class,false))require_once dirname(__DIR__).'/nin-pdf/Cpdf.php';
        $cache=rtrim(sys_get_temp_dir(),'/\\').'/adildata-nin-pdf';
        if(!is_dir($cache)&&!@mkdir($cache,0700,true)&&!is_dir($cache))throw new RuntimeException('PDF temporary storage is unavailable.',503);
        $pdf=new \Dompdf\Cpdf([0,0,595.28,841.89],false,$cache,$cache);$pdf->addInfo('Title',ucfirst($type).' NIN Slip');$pdf->addInfo('Producer','Adildata - reference NIN layouts');$pdf->addInfo('Subject','Identity data supplied by Dojah');
        $fontRoot=dirname(__DIR__).'/nin-pdf/fonts/';
        $text=function(float $x,float $y,float $size,string $value,string $font='Helvetica',float $width=0,float $spacing=0)use($pdf,$fontRoot){
            $pdf->selectFont($fontRoot.$font,'WinAnsiEncoding');$value=preg_replace('/[\r\n\t]+/',' ',trim($value));
            if($width>0){while($size>4&&$pdf->getTextWidth($size,$value,0,$spacing)>$width)$size-=0.25;}
            $pdf->setColor([0,0,0]);$pdf->addText($x,841.89-$y-$size,$size,$value,0,0,$spacing);
        };
        $picture=function(string $bytes,float $x,float $y,float $w,float $h,string $key)use($pdf){
            $img=@imagecreatefromstring($bytes);if(!$img)throw new RuntimeException('The saved slip image is invalid.',422);
            $pdf->addImagePng($img,$key,$x,841.89-$y-$h,$w,$h);imagedestroy($img);
        };
        $asset=__DIR__.'/nin-assets/'.$type.'.png';if($type!=='basic'&&!is_file($asset))throw new RuntimeException('The selected NIN design is not installed.',503);
        $nin=preg_replace('/\D/','',(string)($d['nin']??''));if(strlen($nin)!==11)throw new RuntimeException('The saved NIN is invalid.',422);
        $photo=null;
        try{$photo=base64_decode(explode(',',self::image((string)($d['photo']??'')),2)[1],true);}
        catch(RuntimeException $error){if(!in_array($type,['regular','basic'],true))throw $error;}
        $given=trim(($d['first_name']??'').' '.($d['middle_name']??''));$surname=(string)($d['last_name']??'');$gender=strtoupper(substr((string)($d['gender']??''),0,1));
        $dob=(string)($d['date_of_birth']??'');$date=\DateTimeImmutable::createFromFormat('!Y-m-d',$dob);if($date)$dob=strtoupper($date->format('d M Y'));
        $formatted=substr($nin,0,4).' '.substr($nin,4,3).' '.substr($nin,7);
        if ($type === 'basic') {
            $text(48,56,18,'Basic NIN Slip','Helvetica-Bold');
            $text(48,84,11,'National Identification Number');
            if ($photo !== null) $picture($photo,48,136,118,157,'basic-holder');
            $rows=['NIN'=>$formatted,'First Name'=>$d['first_name']??'','Middle Name'=>$d['middle_name']??'',
                'Last Name'=>$surname,'Phone Number'=>$d['phone_number']??'','Date of Birth'=>$dob,'Gender'=>$d['gender']??''];
            $text(192,113,12,'Personal Information','Helvetica-Bold');
            $pdf->setStrokeColor([0.72,0.76,0.74]);
            $y=138;
            foreach ($rows as $label=>$value) {
                $pdf->line(192,841.89-$y,547,841.89-$y);
                $text(192,$y+9,10,$label,'Helvetica-Bold');
                $text(322,$y+9,11,(string)$value,'Helvetica',225);
                $y+=26;
            }
            $pdf->line(192,841.89-$y,547,841.89-$y);
        }elseif($type==='regular'){
            $x=42.5;$y=141.8;$pdf->addPngFromFile($asset,$x,841.89-$y-226.8,504,226.8);
            $text($x+5,$y+61,7,'Tracking ID:','Helvetica-Bold');$text($x+5,$y+85,8,'NIN:','Helvetica-Bold');
            $text($x+134,$y+59,8,'Surname:','Helvetica-Bold');$text($x+134,$y+85,8,'First Name:','Helvetica-Bold');
            $text($x+134,$y+111,8,'Middle Name:','Helvetica-Bold');$text($x+134,$y+134,8,'Gender:','Helvetica-Bold');$text($x+289,$y+58,8,'Address:','Helvetica-Bold');
            $text($x+51,$y+61,7,(string)($d['tracking_id']??''),'Helvetica',112);
            $text($x+51,$y+85,8,$nin,'Helvetica',110);
            $text($x+200,$y+59,9,$surname,'Helvetica',92);$text($x+200,$y+85,9,(string)($d['first_name']??''),'Helvetica',92);
            $text($x+213,$y+111,9,(string)($d['middle_name']??''),'Helvetica',80);$text($x+200,$y+134,9,$gender);
            $address=(string)($d['residence_adressline']??$d['address']??'');$lines=preg_split('/\s+/',$address);$line='';$lineNo=0;
            foreach($lines as $word){if(strlen($line.' '.$word)>28&&$line!==''){$text($x+289,$y+70+$lineNo*12,8,$line,'Helvetica',133);$lineNo++;$line='';if($lineNo===4)break;}$line=trim($line.' '.$word);}
            if($lineNo<4)$text($x+289,$y+70+$lineNo*12,8,$line,'Helvetica',133);
            $text($x+289,$y+120,8,(string)($d['residence_lga']??''),'Helvetica',133);$text($x+289,$y+132,8,(string)($d['residence_state']??''),'Helvetica',133);
            if($photo!==null)$picture($photo,$x+430,$y+55,71.3,89.8,'holder-photo');
            else $text($x+439,$y+92,7,'Photo unavailable','Helvetica',58);
        }else{
            $qr=($d['qr_source']??'backend')==='provider'?(string)($d['qrcode']??''):QrImage::card($d);
            if(!preg_match('~^data:image/png;base64,[A-Za-z0-9+/=\r\n]+$~D',$qr))throw new RuntimeException('The saved slip QR image is unavailable.',422);
            $qrBytes=base64_decode(explode(',',$qr,2)[1],true);
            if($type==='improved'){
                $x=186;$y=144;$pdf->addPngFromFile($asset,$x,841.89-$y-310,256,310);
                foreach([[31,'Please find below your Improved NIN Slip'],[46,'You may cut it out of the paper, fold and laminate as desired.'],[61,'For your security & privacy, please DO NOT permit others to make photocopies of this slip.']] as $headline){
                    $pdf->selectFont($fontRoot.'Helvetica-Bold','WinAnsiEncoding');$left=(595.28-$pdf->getTextWidth(11,$headline[1]))/2;
                    $text($left,$headline[0],11,$headline[1],'Helvetica-Bold');
                }
                $pdf->selectFont($fontRoot.'Courier');$pdf->setColor([0.87,0.87,0.87]);
                foreach([[12,120],[47,148],[167,43],[187,92]] as $p)$pdf->addText($x+$p[0],841.89-($y+$p[1]),7,$nin,-45);
                $text($x+196,$y+13,10,'NGA','Courier',45,1.2);
                $text($x+71,$y+40,6,'Surname/Nom');$text($x+71,$y+48,7,strtoupper($surname),'Courier-Bold',103,1);
                $text($x+71,$y+63,6,'Given Names/Prenoms');$text($x+71,$y+71,7,strtoupper($given),'Courier-Bold',103,1);
                $text($x+71,$y+86,6,'Date of Birth');$text($x+71,$y+94,7,$dob,'Courier-Bold',103,1);
                $text($x+66,$y+116,7,'National Identification Number (NIN)','Helvetica-Bold',188);
                $text($x+42,$y+120,21,$formatted,'Courier-Bold',235,0.4);
                $picture($photo,$x+8.3,$y+33.5,55,72,'photo-'.$nin);$picture($qrBytes,$x+174,$y+33.5,68,68,'qr-'.$nin);
            }else{
                $x=119;$y=244;$pdf->addPngFromFile($asset,$x,841.89-$y-356,356,356);
                $text($x+118,$y+51,8,strtoupper($surname),'Courier-Bold',114);
                $text($x+118,$y+77,8,strtoupper($given),'Courier-Bold',120);
                $text($x+118,$y+103,9,$dob,'Courier-Bold',110,0.5);$text($x+203,$y+103,9,$gender,'Courier-Bold');
                $issued=(string)($d['issued_at']??$d['created_at']??'');try{$issued=(new \DateTimeImmutable($issued?:'now',new \DateTimeZone('Africa/Lagos')))->format('d M Y');}catch(\Throwable $e){$issued='';}
                $text($x+254,$y+123,7,strtoupper($issued),'Courier-Bold',65,0.4);
                $text($x+73,$y+150,20,$formatted,'Courier-Bold',260,2.5);
                $picture($photo,$x+54,$y+41,59.4,82,'photo-'.$nin);$picture($qrBytes,$x+241,$y+19,72,68,'qr-'.$nin);
            }
        }
        return $pdf->output();
    }
}

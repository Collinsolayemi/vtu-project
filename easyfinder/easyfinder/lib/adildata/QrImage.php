<?php
namespace Adildata;
final class QrImage {
    public static function card(array $identity):string {
        $fields=array_intersect_key($identity,array_flip(['nin','first_name','middle_name','last_name','date_of_birth','gender']));
        return self::png(json_encode($fields,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    public static function png(string $data): string {
        $matrix=\BaconQrCode\Encoder\Encoder::encode($data,\BaconQrCode\Common\ErrorCorrectionLevel::M(),'UTF-8')->getMatrix();
        $modules=$matrix->getWidth();$scale=4;$margin=4;$size=($modules+2*$margin)*$scale;$pixels='';
        for($y=-$margin;$y<$modules+$margin;$y++){
            $line='';
            for($x=-$margin;$x<$modules+$margin;$x++)$line.=str_repeat($x>=0&&$y>=0&&$x<$modules&&$y<$modules&&$matrix->get($x,$y)===1?"\x00":"\xff",$scale);
            $pixels.=str_repeat("\x00".$line,$scale);
        }
        $chunk=fn($type,$value)=>pack('N',strlen($value)).$type.$value.pack('N',crc32($type.$value));
        return 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$size,$size,8,0,0,0,0)).$chunk('IDAT',gzcompress($pixels,9)).$chunk('IEND',''));
    }
}

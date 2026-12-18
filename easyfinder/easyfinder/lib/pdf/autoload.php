<?php
spl_autoload_register(function(string $class): void {
    if($class==='Dompdf\\Cpdf'){require_once __DIR__.'/dompdf/dompdf/lib/Cpdf.php';return;}
    foreach(['Dompdf\\'=>'/dompdf/dompdf/src/','FontLib\\'=>'/dompdf/php-font-lib/src/FontLib/','Svg\\'=>'/dompdf/php-svg-lib/src/Svg/','Masterminds\\'=>'/masterminds/html5/src/','Sabberworm\\CSS\\'=>'/sabberworm/php-css-parser/src/'] as $prefix=>$dir){
        if(strncmp($class,$prefix,strlen($prefix))!==0)continue;
        $file=__DIR__.$dir.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if(is_file($file))require_once $file;
        return;
    }
},true,true);

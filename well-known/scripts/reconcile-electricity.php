<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/config/electricity.php';
try{echo json_encode(adildata_electricity()->reconcile((int)($argv[1]??20)),JSON_PRETTY_PRINT),PHP_EOL;}
catch(Throwable $error){fwrite(STDERR,"Electricity reconciliation could not run. Check database/provider configuration.\n");exit(1);}

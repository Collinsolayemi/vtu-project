<?php
require_once __DIR__ . '/config/mobile-push.php';

function sendUserPushNotification($conn, $email, $title, $body, $data = []): array
{
    return adildata_mobile_push()->create(null, ['email'=>$email, 'title'=>$title, 'body'=>$body, 'data'=>$data]);
}

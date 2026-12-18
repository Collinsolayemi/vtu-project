<?php

function adildata_admin_notification_db(): mysqli
{
    $conn = \EduTech\DB\Conn::instance()->mysqliConnection();
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS admin_notifications_tbl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        notif_type ENUM('important','update','promotion','system_alert','general') DEFAULT 'general',
        priority ENUM('low','medium','high') DEFAULT 'medium',
        target ENUM('all','specific') DEFAULT 'all',
        target_email VARCHAR(255) NULL,
        status ENUM('draft','pending','sent','failed') DEFAULT 'draft',
        channels VARCHAR(100) DEFAULT 'inapp',
        scheduled_at DATETIME NULL,
        sent_at DATETIME NULL,
        created_by VARCHAR(255) NULL,
        total_recipients INT DEFAULT 0,
        delivered_count INT DEFAULT 0,
        read_count INT DEFAULT 0,
        failed_count INT DEFAULT 0,
        email_sent INT DEFAULT 0,
        sms_sent INT DEFAULT 0,
        legacy_notif_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS admin_notif_delivery_tbl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        notification_id INT NOT NULL,
        user_id INT NULL,
        user_name VARCHAR(255) NULL,
        user_email VARCHAR(255) NULL,
        user_phone VARCHAR(50) NULL,
        delivery_status ENUM('pending','sent','delivered','failed','read') DEFAULT 'sent',
        sent_at DATETIME NULL,
        delivered_at DATETIME NULL,
        read_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_notif_id (notification_id),
        INDEX idx_user_email (user_email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS admin_notif_api_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        setting_key VARCHAR(100) NOT NULL UNIQUE,
        setting_value TEXT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS notifications_tbl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        type ENUM('info','success','warning','danger') DEFAULT 'info',
        target ENUM('all','specific') DEFAULT 'all',
        target_email VARCHAR(255) NULL,
        created_by VARCHAR(255) NULL,
        is_read_by LONGTEXT NULL,
        status TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $conn;
}

function adildata_publish_scheduled_notifications(mysqli $conn): int
{
    $jobs = $conn->query("SELECT id FROM admin_notifications_tbl
        WHERE status='pending' AND scheduled_at<=NOW() ORDER BY scheduled_at,id");
    $published = 0;
    while ($job = $jobs->fetch_assoc()) {
        $id = (int) $job['id'];
        $conn->begin_transaction();
        try {
            $notification = $conn->query("SELECT * FROM admin_notifications_tbl
                WHERE id=$id AND status='pending' AND scheduled_at<=NOW() FOR UPDATE")->fetch_assoc();
            if (!$notification || !in_array('inapp', explode(',', $notification['channels'] ?? 'inapp'), true)) {
                $conn->commit();
                continue;
            }
            $all = $notification['target'] === 'all';
            $email = $notification['target_email'];
            $recipients = $conn->prepare("INSERT INTO admin_notif_delivery_tbl
                (notification_id,user_id,user_name,user_email,user_phone,delivery_status,sent_at)
                SELECT ?,id,TRIM(CONCAT(sname,' ',oname)),email,phone,'sent',NOW()
                FROM users_tbl WHERE status=1 AND (?=1 OR email=?)");
            $recipients->bind_param('iis', $id, $all, $email);
            $recipients->execute();
            $total = $recipients->affected_rows;
            $map = ['important' => 'warning', 'update' => 'info', 'promotion' => 'success', 'system_alert' => 'danger'];
            $type = $map[$notification['notif_type']] ?? 'info';
            $legacyId = null;
            if ($total > 0) {
                $insert = $conn->prepare('INSERT INTO notifications_tbl(title,message,type,target,target_email,created_by,status)
                    VALUES(?,?,?,?,?,?,1)');
                $insert->bind_param('ssssss', $notification['title'], $notification['message'], $type,
                    $notification['target'], $email, $notification['created_by']);
                $insert->execute();
                $legacyId = $conn->insert_id;
            }
            $status = $total > 0 ? 'sent' : 'failed';
            $update = $conn->prepare('UPDATE admin_notifications_tbl SET status=?,sent_at=NOW(),
                total_recipients=?,delivered_count=0,legacy_notif_id=? WHERE id=?');
            $update->bind_param('siii', $status, $total, $legacyId, $id);
            $update->execute();
            $conn->commit();
            if ($total > 0) {
                try {
                    require_once __DIR__ . '/mobile-push.inc.php';
                    $pushTitle = trim(preg_replace('/\s+/', ' ', strip_tags((string) $notification['title'])));
                    $pushBody  = trim(preg_replace('/\s+/', ' ', strip_tags((string) $notification['message'])));
                    if (strlen($pushTitle) > 120) {
                        $pushTitle = function_exists('mb_strcut') ? mb_strcut($pushTitle, 0, 120, 'UTF-8') : substr($pushTitle, 0, 120);
                    }
                    if (strlen($pushBody) > 520) {
                        $pushBody = function_exists('mb_strcut') ? mb_strcut($pushBody, 0, 520, 'UTF-8') : substr($pushBody, 0, 520);
                    }
                    if ($pushTitle !== '' && $pushBody !== '') {
                        $pushInput = ['title' => $pushTitle, 'body' => $pushBody, 'data' => ['screen' => 'Notifications']];
                        if (!$all && is_string($email) && $email !== '') {
                            $pushInput['email'] = $email;
                        }
                        adildata_web_mobile_push()->create(null, $pushInput, $all);
                    }
                } catch (Throwable $pushError) {
                    error_log('[ADILDATA_SCHEDULED_PUSH] ' . $pushError->getMessage());
                }
            }
            $published += (int) ($total > 0);
        } catch (Throwable $error) {
            $conn->rollback();
            throw $error;
        }
    }
    return $published;
}

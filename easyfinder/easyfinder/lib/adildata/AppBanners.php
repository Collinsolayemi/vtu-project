<?php

namespace Adildata;

use PDO;
use RuntimeException;
use Throwable;

final class AppBanners
{
    private const MAX_IMAGE_BYTES = 3 * 1024 * 1024;
    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
    private bool $ready = false;

    public function __construct(private object $db)
    {
    }

    private function query(string $sql, array $values = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    private function prepare(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS app_banners (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(120) NOT NULL, target_url VARCHAR(512) NOT NULL DEFAULT '',
            image_mime VARCHAR(25) NOT NULL, image_bytes MEDIUMBLOB NOT NULL,
            image_version CHAR(64) CHARACTER SET ascii NOT NULL,
            width INT UNSIGNED NOT NULL, height INT UNSIGNED NOT NULL,
            sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT NOT NULL, updated_by INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX banner_feed (active, sort_order, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->ready = true;
    }

    public function assertAdmin(int $actor): void
    {
        $role = $this->query('SELECT admin_role FROM users_tbl WHERE id=? AND status=1', [$actor])->fetchColumn();
        if (!$role || !in_array('1', array_map('trim', explode(',', (string) $role)), true)) {
            throw new RuntimeException('Administrator access required.', 403);
        }
    }

    private static function text($value, int $limit, string $field): string
    {
        if (!is_string($value) || strlen(trim($value)) > $limit || !preg_match('//u', $value)) {
            throw new RuntimeException("Invalid $field.", 400);
        }
        return trim($value);
    }

    public static function id($value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9]\d{0,9}$/D', (string) $value) || (int) $value > 4294967295) {
            throw new RuntimeException('A valid banner ID is required.', 400);
        }
        return (int) $value;
    }

    private static function url($value): string
    {
        $url = self::text($value, 512, 'link');
        if ($url !== '') {
            $parts = parse_url($url);
            if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || !filter_var($url, FILTER_VALIDATE_URL)) {
                throw new RuntimeException('Use an HTTPS link.', 400);
            }
        }
        return $url;
    }

    private static function encodeUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name']) || ($file['size'] ?? 0) > self::MAX_IMAGE_BYTES) {
            throw new RuntimeException('Upload a JPG, PNG or WebP image up to 3 MB.', 400);
        }
        $raw = file_get_contents($file['tmp_name'], false, null, 0, self::MAX_IMAGE_BYTES + 1);
        $size = is_string($raw) && $raw !== '' ? @getimagesizefromstring($raw) : false;
        if (!$size || strlen($raw) > self::MAX_IMAGE_BYTES || !isset(self::IMAGE_TYPES[$size[2]]) || $size[0] * $size[1] > 8000000) {
            throw new RuntimeException('Upload a valid JPG, PNG or WebP image of at most 8 megapixels.', 400);
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new RuntimeException('Banner image processing is unavailable.', 503);
        }
        $image = @imagecreatefromstring($raw);
        if (!$image) {
            throw new RuntimeException('The banner image could not be read.', 400);
        }
        ob_start();
        try {
            if ($size[2] !== IMAGETYPE_JPEG) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            $encoded = match ($size[2]) {
                IMAGETYPE_JPEG => imagejpeg($image, null, 90),
                IMAGETYPE_PNG => imagepng($image, null, 8),
                IMAGETYPE_WEBP => imagewebp($image, null, 90),
            };
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
            imagedestroy($image);
        }
        if (!$encoded || !$bytes || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new RuntimeException('Use a smaller banner image.', 400);
        }
        return [self::IMAGE_TYPES[$size[2]], $bytes, hash('sha256', $bytes), $size[0], $size[1]];
    }

    private static function banner(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'title' => $row['title'], 'target_url' => $row['target_url'],
            'image_path' => '/api.php?action=app_banner_image&id=' . (int) $row['id'] . '&v=' . $row['image_version'],
            'image_version' => $row['image_version'], 'width' => (int) $row['width'], 'height' => (int) $row['height'],
            'sort_order' => (int) $row['sort_order'], 'active' => (bool) $row['active'], 'updated_at' => $row['updated_at'],
        ];
    }

    public function listing(?int $actor = null): array
    {
        if ($actor !== null) {
            $this->assertAdmin($actor);
        }
        $this->prepare();
        $sql = 'SELECT id,title,target_url,image_version,width,height,sort_order,active,updated_at FROM app_banners'
            . ($actor === null ? ' WHERE active=1' : '') . ' ORDER BY sort_order,id';
        return array_map(self::banner(...), $this->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    public function image(int $id, string $version, ?int $actor = null): array
    {
        if ($actor !== null) {
            $this->assertAdmin($actor);
        }
        $this->prepare();
        $sql = 'SELECT image_mime,image_bytes FROM app_banners WHERE id=? AND image_version=?' . ($actor === null ? ' AND active=1' : '');
        $image = $this->query($sql, [$id, $version])->fetch(PDO::FETCH_ASSOC);
        if (!$image) {
            throw new RuntimeException('Banner image not found.', 404);
        }
        return $image;
    }

    public static function stream(array $image): void
    {
        header('Content-Type: ' . $image['image_mime']);
        header('Content-Length: ' . strlen($image['image_bytes']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
            echo $image['image_bytes'];
        }
    }

    public function save(int $actor, array $input, ?array $file): array
    {
        $this->assertAdmin($actor);
        $id = isset($input['id']) && $input['id'] !== '' ? self::id($input['id']) : null;
        $image = $file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? self::encodeUpload($file) : null;
        if (!$id && !$image) {
            throw new RuntimeException('A banner image is required.', 400);
        }
        $this->prepare();
        $this->db->beginTransaction();
        try {
            $saved = $id ? $this->query('SELECT title,target_url,sort_order,active FROM app_banners WHERE id=? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC) : null;
            if ($id && !$saved) {
                throw new RuntimeException('Banner not found.', 404);
            }
            $title = self::text($input['title'] ?? $saved['title'] ?? '', 120, 'title');
            if ($title === '') {
                throw new RuntimeException('Enter a banner title.', 400);
            }
            $url = self::url($input['target_url'] ?? $saved['target_url'] ?? '');
            $position = filter_var($input['sort_order'] ?? $saved['sort_order'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);
            $activeValue = $input['active'] ?? $saved['active'] ?? true;
            $active = is_scalar($activeValue) ? filter_var($activeValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
            if ($position === false || $active === null) {
                throw new RuntimeException('Enter a valid display order and active status.', 400);
            }
            if ($id) {
                $sql = 'UPDATE app_banners SET title=?,target_url=?,sort_order=?,active=?,updated_by=?';
                $values = [$title, $url, $position, (int) $active, $actor];
                if ($image) {
                    $sql .= ',image_mime=?,image_bytes=?,image_version=?,width=?,height=?';
                    array_push($values, ...$image);
                }
                $this->query($sql . ' WHERE id=?', [...$values, $id]);
            } else {
                $this->query('INSERT INTO app_banners(title,target_url,sort_order,active,created_by,updated_by,image_mime,image_bytes,image_version,width,height) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                    [$title, $url, $position, (int) $active, $actor, $actor, ...$image]);
                $id = (int) $this->db->lastInsertId();
            }
            $row = $this->query('SELECT id,title,target_url,image_version,width,height,sort_order,active,updated_at FROM app_banners WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
            $this->db->commit();
            return self::banner($row);
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function remove(int $actor, int $id): void
    {
        $this->assertAdmin($actor);
        $this->prepare();
        if ($this->query('DELETE FROM app_banners WHERE id=?', [$id])->rowCount() !== 1) {
            throw new RuntimeException('Banner not found.', 404);
        }
    }
}

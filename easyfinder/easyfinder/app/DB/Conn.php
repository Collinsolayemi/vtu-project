<?php

namespace EduTech\DB;

use \PDO;

/**
 * Represent the Connection
 */
class Conn
{

    private static $conn;
    private $host;
    private $db;
    private $user;
    private $pass;
    private $port;
    public  $charset = 'utf8mb4';
    protected static $instance;
    protected static $pdo;
    /**
     * Connect to the database and return an instance of \PDO object
     * @return \PDO
     * @throws \Exception
     */
    public function __construct()
    {
        // read parameters in the ini configuration file
        $params = getenv('ADILDATA_WEB_DB_PROFILE') === 'local'
            ? ['host'=>getenv('ADILDATA_WEB_DB_HOST'),'port'=>getenv('ADILDATA_WEB_DB_PORT'),'database'=>getenv('ADILDATA_WEB_DB_NAME'),'user'=>getenv('ADILDATA_WEB_DB_USER'),'password'=>getenv('ADILDATA_WEB_DB_PASSWORD')]
            : parse_ini_file(__DIR__ . '/db_credentials.ini');
        if (getenv('ADILDATA_WEB_DB_PROFILE') === 'local' && !in_array($params['host'],['127.0.0.1','localhost'],true)) throw new \RuntimeException('Local test database must use a loopback host.');
        if ($params === false) {
            throw new \Exception("Error reading database configuration file");
        }

        $this->host = $params['host'];
        $this->port =  $params['port'];
        $this->db = $params['database'];
        $this->user =  $params['user'];
        $this->pass = $params['password'];
        // connect to the postgresql database

        $options = [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $conStr = sprintf("mysql:host=%s;dbname=%s;charset=$this->charset;port=%d", $this->host, $this->db, $this->port);

        self::$pdo = new PDO($conStr, $this->user, $this->pass, $options);
    }

    // a classical static method to make it universally available
    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self;
        }
        return self::$instance;
    }

    public function mysqliConnection(): \mysqli
    {
        $connection = new \mysqli($this->host, $this->user, $this->pass, $this->db, (int) $this->port);
        $connection->set_charset($this->charset);
        return $connection;
    }

    // a proxy to native PDO methods
    public function __call($method, $args)
    {
        return call_user_func_array(array(self::$pdo, $method), $args);
    }

    // a helper function to run prepared statements smoothly
    public function run_select($sql, $args = [])
    {
        if (!$args) {
            $query = self::$pdo->prepare($sql, array(PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY));
            // Execute the query
            $query->execute();
            // Check if row is actually returned
            if ($query->rowCount() > 0) {
                $row = $query->fetchAll(PDO::FETCH_OBJ);
                return $row;
            }
        }
        $query = self::$pdo->prepare($sql, array(PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY));
        $query->execute($args);
        // Check if row is actually returned
        if ($query->rowCount() > 0) {
            $row = $query->fetchAll(PDO::FETCH_OBJ);
            return $row;
        }
    }

    public function run_insert($sql, $args = [])
    {
        if (!$args) {
            $query = self::$pdo->prepare($sql, array(PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY));
            // Execute the query
            if ($query->execute()) {
                return $this;
            }
        }
        $query = self::$pdo->prepare($sql, array(PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY));
        if ($query->execute($args)) {
            return true;
        }
    }

    public function run_update($sql, $args = []){
        if (!$args) {
            $query = self::$pdo->prepare($sql, array(PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY));
            // Execute the query
            if ($query->execute()) {
                return $this;
            }
        }
        $query = self::$pdo->prepare($sql, array(PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY));
        if ($query->execute($args)) {
            return true;
        }
    }
}

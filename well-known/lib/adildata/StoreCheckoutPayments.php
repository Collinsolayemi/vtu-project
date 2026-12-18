<?php
namespace Adildata;

use PDO;
use RuntimeException;

require_once __DIR__ . '/ManagedFulfilment.php';

final class StoreCheckoutPayments
{
    private bool $ready=false;
    public function __construct(private ServiceLedger $db,private StoreProviders $provider,private ManagedFulfilment $orders) {}

    public function prepare(): void
    {
        if ($this->ready) return;
        $this->db->query("CREATE TABLE IF NOT EXISTS store_checkout_payments (
            reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            instructions JSON NULL, provisioned_at DATETIME NULL, settled_id VARCHAR(24) CHARACTER SET ascii NULL UNIQUE,
            settled_state VARCHAR(24) CHARACTER SET ascii NULL
        ) ENGINE=InnoDB");
        $this->db->query("CREATE TABLE IF NOT EXISTS store_checkout_exceptions (
            provider_id VARCHAR(24) CHARACTER SET ascii PRIMARY KEY,reference VARCHAR(64) CHARACTER SET ascii NOT NULL,
            amount DECIMAL(14,2) NOT NULL,reason VARCHAR(30) NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        $this->ready=true;
    }

    private function order(int $user,string $ref): array
    {
        $row=$this->orders->listing('store',$user,null,['reference'=>$ref])['order'];
        if (!in_array($row['details']['payment_method'] ?? '', ['bank_transfer','card'],true)) throw new RuntimeException('Online payment not found.',404);
        return $row;
    }

    private function instructions(array $order,array $reply): ?array
    {
        $method=$order['details']['payment_method'];
        if ($method==='card') {
            $link=$reply['link'] ?? '';
            if (!is_string($link)||!filter_var($link,FILTER_VALIDATE_URL)||parse_url($link,PHP_URL_SCHEME)!=='https'
                ||parse_url($link,PHP_URL_USER)!==null
                ||!in_array(parse_url($link,PHP_URL_HOST),['checkout.flutterwave.com','checkout-v2.flutterwave.com','flutterwave.com','sandbox.flutterwave.com'],true)) return null;
            return ['checkout_url'=>$link,'expires_at'=>$order['details']['payment_expires_at']];
        }
        $number=$reply['account_number'] ?? '';
        $bank=$reply['bank_name'] ?? '';
        if (!is_string($number)||!preg_match('/^\d{10}$/D',$number)||!is_string($bank)||$bank===''||
            strtolower((string)($reply['account_status'] ?? 'active'))!=='active') return null;
        if (isset($reply['amount'])) {
            try { if (ServiceLedger::money(ServiceLedger::amount($reply['amount']))!==$order['amount']) return null; }
            catch (RuntimeException $e) { return null; }
        }
        $expiry=$order['details']['payment_expires_at'];
        if (isset($reply['expiry_date'])) {
            $value=$reply['expiry_date'];
            $time=is_numeric($value)?(int)$value:(is_string($value)?strtotime($value):false);
            if ($time>20000000000) $time=intdiv($time,1000);
            if (!$time || $time<=time()) return null;
            $expiry=min($expiry,gmdate('Y-m-d H:i:s',$time));
        }
        return ['bank_name'=>$bank,'account_number'=>$number,'account_name'=>$reply['account_name'] ?? $reply['accountName'] ?? $this->provider->accountLabel(),'expires_at'=>$expiry];
    }

    public function start(array $user,array $input): array
    {
        $method=$input['payment_method'] ?? '';
        if (!in_array($method,['bank_transfer','card'],true)) throw new RuntimeException('Select card or bank transfer.',400);
        if (!$this->provider->paymentEnabled($method)) throw new RuntimeException('This payment method is not configured.',503);
        $this->prepare();
        $order=$this->orders->checkout($user,$input,$method);
        $ref=$order['reference'];
        $this->db->query('INSERT IGNORE INTO store_checkout_payments(reference) VALUES(?)',[$ref]);
        $claim=$this->db->query('UPDATE store_checkout_payments p JOIN service_fulfilments o ON o.reference=p.reference SET p.provisioned_at=UTC_TIMESTAMP()
            WHERE p.reference=? AND p.provisioned_at IS NULL AND o.status=\'quoted\'',[$ref]);
        if ($claim->rowCount()===1) {
            $buyer=trim(($user['sname'] ?? '').' '.($user['oname'] ?? '')) ?: 'Adildata customer';
            $reply=$this->provider->payment($method,$ref,$order['amount'],$user['email'],$buyer,$order['details']['delivery']['phone']);
            $instructions=$reply?$this->instructions($order,$reply):null;
            if ($instructions) $this->db->query('UPDATE store_checkout_payments SET instructions=? WHERE reference=?',
                [json_encode($instructions,JSON_THROW_ON_ERROR),$ref]);
        }
        return $this->details($this->order((int)$user['id'],$ref));
    }

    private function details(array $order): array
    {
        $payment=$this->db->query('SELECT instructions,settled_state,provisioned_at FROM store_checkout_payments WHERE reference=?',[$order['reference']])->fetch(PDO::FETCH_ASSOC);
        $instructions=!empty($payment['instructions'])?json_decode($payment['instructions'],true):null;
        $deadline=$instructions['expires_at'] ?? $order['details']['payment_expires_at'];
        $expired=strtotime($deadline.' UTC')<=time();
        $status=$payment['settled_state'] ?? ($expired&&$order['status']==='awaiting_payment'?'expired':$order['status']);
        $instructions=$order['status']==='awaiting_payment'&&!$expired?$instructions:null;
        return ['order'=>$order,'payment'=>['status'=>$status,'reference'=>$order['reference'],'amount'=>$order['amount'],'currency'=>'NGN',
            'expires_at'=>$deadline,'instructions'=>$instructions,'instructions_pending'=>$order['status']==='awaiting_payment'&&!$expired&&!$instructions]];
    }

    public function status(int $user,array $input,bool $cancel=false): array
    {
        $this->prepare();
        $ref=ServiceLedger::text($input['reference'] ?? null,'order reference',64);
        $order=$this->order($user,$ref);
        if ($cancel) {
            if ($order['status']==='cancelled') return $this->details($order);
            if ($order['status']!=='awaiting_payment') throw new RuntimeException('Use order cancellation after payment.',409);
            $this->orders->change('store',$user,['reference'=>$ref,'unpaid_only'=>true],false);
        } elseif (in_array($order['status'],['awaiting_payment','cancelled'],true)) {
            $this->confirm($ref,null);
            $order=$this->order($user,$ref);
            if ($order['status']==='awaiting_payment'&&$this->details($order)['payment']['status']==='expired') {
                $this->orders->change('store',$user,['reference'=>$ref,'unpaid_only'=>true],false);
            }
        }
        return $this->details($this->order($user,$ref));
    }

    public function confirm(string $ref,?string $providerId): string
    {
        $this->prepare();
        if (!preg_match('/^STORE-[a-f0-9]{24}$/D',$ref)) return 'ignored';
        $local=$this->db->query("SELECT o.details,p.instructions FROM service_fulfilments o JOIN store_checkout_payments p ON p.reference=o.reference WHERE o.kind='store' AND o.reference=?",[$ref])->fetch(PDO::FETCH_ASSOC);
        if (!$local) return 'ignored';
        $data=$this->provider->verifyPayment($ref,$providerId);
        if (!$data) return 'unconfirmed';
        $details=json_decode($local['details'],true,512,JSON_THROW_ON_ERROR);
        if (($data['status'] ?? '')!=='successful'||($data['tx_ref'] ?? '')!==$ref||($data['currency'] ?? '')!=='NGN'
            ||($data['payment_type'] ?? '')!==$details['payment_method']||!preg_match('/^\d{1,20}$/D',(string)($data['id'] ?? ''))
            ||($providerId!==null&&(string)$data['id']!==$providerId)) return 'unconfirmed';
        $paidAt=isset($data['created_at'])&&is_string($data['created_at'])?strtotime($data['created_at']):false;
        $instructions=!empty($local['instructions'])?json_decode($local['instructions'],true):[];
        $expiry=strtotime(($instructions['expires_at'] ?? $details['payment_expires_at']).' UTC');
        $amount=ServiceLedger::money(ServiceLedger::amount($data['amount'] ?? null));
        $charged=isset($data['charged_amount'])?ServiceLedger::money(ServiceLedger::amount($data['charged_amount'])):$amount;
        $amountConfirmed=$details['payment_method']==='bank_transfer'?$charged===$amount:ServiceLedger::amount($charged)>=ServiceLedger::amount($amount);
        $within=$paidAt!==false&&$amountConfirmed?$paidAt<=$expiry:null;
        return $this->orders->settleOnline($ref,(string)$data['id'],$amount,$within);
    }

    public function exceptions(int $actor): array
    {
        $this->db->admin($actor);
        $this->prepare();
        return ['exceptions'=>$this->db->query('SELECT * FROM store_checkout_exceptions ORDER BY created_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function expire(int $limit): array
    {
        $this->prepare();
        $this->orders->prepare();
        $limit=max(1,min(30,$limit));
        $rows=$this->db->query("SELECT reference,user_id FROM service_fulfilments WHERE kind='store' AND status='quoted'
            AND COALESCE((SELECT JSON_UNQUOTE(JSON_EXTRACT(p.instructions,'$.expires_at')) FROM store_checkout_payments p
                WHERE p.reference=service_fulfilments.reference),JSON_UNQUOTE(JSON_EXTRACT(details,'$.payment_expires_at')))<=UTC_TIMESTAMP()
            ORDER BY id LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        $failed=0;
        foreach ($rows as $row) try { $this->status((int)$row['user_id'],['reference'=>$row['reference']]); }
        catch (RuntimeException $error) { $failed++; }
        return ['checked'=>count($rows),'failed'=>$failed];
    }
}

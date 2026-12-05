<?php
// DCXV cloud VPS provisioning module for WHMCS: servers live on the reseller's own DCXV account.

if (!defined('WHMCS') && !defined('DCXV_TEST')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/api.php';

use WHMCS\Database\Capsule;

// product option name => [configoptionN, min, max]; a configurable option of the same name overrides it per order.
// Bounds = the widest of the sellable clusters in api-my lib/calcPrice.js; DCXV checks the exact ones per cluster.
const DCXV_OPTS = [
    'Cluster' => [1, 1, 99999],
    'vCPU' => [2, 1, 96],
    'RAM GB' => [3, 1, 256],
    'Disk GB' => [4, 20, 7000],
    'IPv4' => [5, 1, 5],
    'Backups' => [6, 0, 30],
    'OS' => [7, 1, 99999999],
];

const DCXV_ORDER_UNKNOWN = 'DCXV order outcome unknown (%s): the order key is kept, retry Create to get the same order back';

const DCXV_CLIENT_FAIL = 'The action could not be completed. Please try again later or contact support.';

// productSet cmd => the ret api-my answers when the hypervisor took it (SDL/Product.js, cloud branch)
const DCXV_POWER_RET = ['START' => 'STARTED', 'STOP' => 'STOPPED', 'RESET' => 'RESTARTED'];

function dcxv_MetaData()
{
    return [
        'DisplayName' => 'DCXV Cloud VPS',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
    ];
}

function dcxv_ConfigOptions()
{
    return [
        'Cluster' => ['Type' => 'text', 'Size' => '6', 'Default' => '19', 'Description' => 'Cloud cluster id (calcPrice vid; list: dcxv clusters). 19 / 32 = Czechia, 16 = Portugal'],
        'vCPU' => ['Type' => 'text', 'Size' => '4', 'Default' => '2', 'Description' => 'cores'],
        'RAM GB' => ['Type' => 'text', 'Size' => '4', 'Default' => '6', 'Description' => 'GB'],
        'Disk GB' => ['Type' => 'text', 'Size' => '6', 'Default' => '120', 'Description' => 'GB NVMe/SSD'],
        'IPv4' => ['Type' => 'text', 'Size' => '3', 'Default' => '1', 'Description' => 'addresses (1..5)'],
        'Backups' => ['Type' => 'text', 'Size' => '3', 'Default' => '0', 'Description' => 'weekly backup copies kept (0..30)'],
        'OS' => ['Type' => 'text', 'Size' => '8', 'Default' => '', 'Description' => 'Default OS image id (list: dcxv os)'],
    ];
}

function dcxv_opt(array $params, $name)
{
    $o = DCXV_OPTS[$name];
    $v = isset($params['configoptions'][$name]) ? trim((string) $params['configoptions'][$name]) : '';
    if ($v === '') {
        $v = isset($params['configoption' . $o[0]]) ? $params['configoption' . $o[0]] : '';
    }
    $n = dcxv_int($v, $o[1], $o[2]);
    if ($n === null) {
        throw new DcxvError('Invalid product option "' . $name . '": expected a whole number ' . $o[1] . '..' . $o[2]);
    }
    return $n;
}

// runs a module function; every failure becomes the error string WHMCS shows
function dcxv_run(callable $fn)
{
    try {
        return $fn();
    } catch (DcxvError $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        return 'DCXV module error: ' . $e->getMessage();
    }
}

// client area: our own input messages as they are, anything upstream generic (the module log keeps the detail)
function dcxv_client_run(callable $fn)
{
    try {
        return $fn();
    } catch (DcxvInputError $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        return DCXV_CLIENT_FAIL;
    }
}

function dcxv_TestConnection(array $params)
{
    try {
        $data = dcxv_gql($params, 'TestConnection', DCXV_Q_ACCOUNT);
        if (empty($data['userMy']['id'])) {
            throw new DcxvError('The API key was not accepted (revoked, or this WHMCS IP is outside its IP list)');
        }
        return ['success' => true, 'error' => ''];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function dcxv_unpaid($nextPay)
{
    $s = trim((string) $nextPay);
    return $s === '' || $s === '0' || strpos($s, '0000') === 0;
}

// the server's IP, login and root password into the WHMCS service fields
function dcxv_sync(array $params, array $p)
{
    $save = [];
    if (!empty($p['ip'])) {
        $save['Dedicated IP'] = (string) $p['ip'];
    }
    if (!empty($p['login'])) {
        $save['Username'] = (string) $p['login'];
    }
    if (!empty($p['pass'])) {
        $save['Password'] = (string) $p['pass'];
    }
    if ($save) {
        dcxv_prop_save($params, $save);
    }
}

function dcxv_CreateAccount(array $params)
{
    return dcxv_run(function () use ($params) {
        // two Creates of one service at once (a duplicate callback, auto-setup + a manual press) must not both order
        // named locks are server-wide: the database name keeps two WHMCS installs on one MySQL apart
        $lock = ':dcxv-create-' . (int) $params['serviceid'];
        $got = Capsule::select('SELECT GET_LOCK(MD5(CONCAT(DATABASE(), ?)), 0) l', [$lock]);
        if (empty($got[0]->l)) {
            throw new DcxvError('Another Create of this service is running: wait for it, then check the service');
        }
        try {
            return dcxv_create($params);
        } finally {
            Capsule::select('SELECT RELEASE_LOCK(MD5(CONCAT(DATABASE(), ?))) l', [$lock]);
        }
    });
}

// runs under the Create lock; the fields are read from the DB, the serviceProperties cache may predate another Create
function dcxv_create(array $params)
{
    $have = dcxv_field_db($params, DCXV_FIELD_ID);
    if ($have !== '') {
        if (preg_match('/^[1-9][0-9]{0,9}$/D', $have) && hash_equals(dcxv_link_sig($params, $have), dcxv_field_db($params, DCXV_FIELD_LINK))) {
            throw new DcxvError('DCXV server ' . $have . ' is already provisioned for this service: mark the service Active (nothing was ordered)');
        }
        throw new DcxvError('Already provisioned as DCXV server ' . htmlspecialchars($have) . '; terminate it first');
    }
    $oid = dcxv_opt($params, 'OS');
    $os = dcxv_os_list($params);
    if (!isset($os[$oid])) {
        throw new DcxvError('OS id ' . $oid . ' is not in the DCXV catalogue (or is end-of-life)');
    }
    $inp = [
        'type' => 'cloud',
        'vid' => dcxv_opt($params, 'Cluster'),
        'cores' => dcxv_opt($params, 'vCPU'),
        // inpProdOrder types ram / hdd as String
        'ram' => (string) dcxv_opt($params, 'RAM GB'),
        'hdd' => (string) dcxv_opt($params, 'Disk GB'),
        'ip' => dcxv_opt($params, 'IPv4'),
        'backup' => dcxv_opt($params, 'Backups'),
        'os' => $os[$oid],
        'oid' => $oid,
    ];
    $host = dcxv_valid_ptr(isset($params['domain']) ? $params['domain'] : '');
    if ($host !== null) {
        $inp['hostname'] = $host;
    }

    $calc = dcxv_gql($params, 'productCalcPrice', DCXV_Q_CALC_PRICE, ['inp' => $inp]);
    $calc = isset($calc['productCalcPrice']) ? $calc['productCalcPrice'] : null;
    if (!is_array($calc) || empty($calc['ok'])) {
        throw new DcxvError('DCXV price check failed: ' . (isset($calc['reason']) ? $calc['reason'] : 'unknown error'));
    }
    $price = (float) $calc['price'];

    // no order without a signable link afterwards
    dcxv_link_secret();
    // one key per provisioning attempt: a retry after a lost answer gets the same order back, not a second one
    $idem = dcxv_field_db($params, DCXV_FIELD_ORDER_KEY);
    $fresh = false;
    // only a key this module made for this service (a copied / hand-typed one would fetch another service's order)
    if (!preg_match('/^whmcs-' . (int) $params['serviceid'] . '-[0-9a-f]{8}$/D', $idem)) {
        // a stored key may belong to an order already charged: only a fresh attempt passes the balance gate
        $can = dcxv_gql($params, 'userCanSpend', DCXV_Q_CAN_SPEND, ['amount' => $price]);
        if (empty($can['userCanSpend'])) {
            throw new DcxvError('DCXV balance too low for this server (' . number_format($price, 2) . ' a month): top up the reseller account');
        }
        $idem = 'whmcs-' . (int) $params['serviceid'] . '-' . bin2hex(random_bytes(4));
        dcxv_prop_save($params, [DCXV_FIELD_ORDER_KEY => $idem]);
        dcxv_admin_only($params);
        $fresh = true;
    }
    $inp['price'] = $price;
    $inp['idem'] = $idem;
    try {
        $data = dcxv_gql($params, 'productOrder', DCXV_M_ORDER, ['inp' => $inp]);
    } catch (DcxvNoAnswer $e) {
        // e.g. a 504 from nginx while api-my still places the order
        throw new DcxvError(sprintf(DCXV_ORDER_UNKNOWN, $e->getMessage()));
    }
    if (!empty($data['productOrder']['err'])) {
        if (!$fresh) {
            // a reused key may hold an earlier lost-answer order that this refusal hides
            throw new DcxvError('DCXV: ' . $data['productOrder']['err'] . '; an earlier attempt may have placed order key ' . $idem . ': check DCXV, then Re-link');
        }
        // a refusal of a new key placed nothing: the next attempt is a new order
        dcxv_clear_key($params);
    }
    if (!isset($data['productOrder']) || !is_array($data['productOrder'])) {
        throw new DcxvError(sprintf(DCXV_ORDER_UNKNOWN, 'no answer, or the API key lacks the write + billing scope'));
    }
    $order = dcxv_payload($data, 'productOrder');
    if (empty($order['id'])) {
        throw new DcxvError('DCXV did not return a server id');
    }
    $id = (int) $order['id'];
    $holder = dcxv_id_holder($params, $id);
    if ($holder) {
        throw new DcxvError('DCXV answered server ' . $id . ', which WHMCS service ' . $holder . ' already holds: not saved, check DCXV');
    }
    if (dcxv_unpaid(isset($order['next_pay']) ? $order['next_pay'] : '')) {
        // placed but not paid: remove it (a never-paid order is outside the minimum term) rather than leave it waiting at DCXV;
        // read it again first: a top-up meanwhile (or a reused key's older order) may have paid it
        $removed = false;
        $now = null;
        try {
            $now = dcxv_product($params, $id);
        } catch (DcxvError $e) {
            // unknown state: remove nothing, keep the id
        }
        // paid meanwhile: a failure while saving it must surface as is, never as "unpaid, terminate"
        if ($now !== null && !dcxv_unpaid(isset($now['next_pay']) ? $now['next_pay'] : '')) {
            return dcxv_create_save($params, $id, $now);
        }
        if ($now !== null) {
            try {
                $rem = dcxv_gql($params, 'productRem', DCXV_M_REM, ['id' => $id]);
                $removed = isset($rem['productRem']) && $rem['productRem'] === true;
            } catch (DcxvError $e) {
                $removed = false;
            }
        }
        if ($removed) {
            dcxv_clear_key($params);
            throw new DcxvError('DCXV balance too low for this server, nothing ordered (the unpaid order ' . $id . ' was removed): top up the reseller account');
        }
        dcxv_prop_save($params, [DCXV_FIELD_ID => (string) $id, DCXV_FIELD_LINK => dcxv_link_sig($params, $id)]);
        dcxv_admin_only($params);
        throw new DcxvError('An unpaid DCXV order ' . $id . ' exists and could not be removed: terminate this service (or top up the DCXV balance to deploy it)');
    }
    return dcxv_create_save($params, $id, $order);
}

function dcxv_clear_key(array $params)
{
    dcxv_prop_save($params, [DCXV_FIELD_ORDER_KEY => '']);
    dcxv_field_clear_all($params, [DCXV_FIELD_ORDER_KEY]);
}

// the ordered id saved and signed; anything failing after that must not lead to another Create
function dcxv_create_save(array $params, $id, array $order)
{
    dcxv_prop_save($params, [DCXV_FIELD_ID => (string) $id, DCXV_FIELD_LINK => dcxv_link_sig($params, $id)]);
    try {
        dcxv_admin_only($params);
        dcxv_sync($params, $order);
    } catch (Throwable $e) {
        throw new DcxvError('DCXV server ' . $id . ' is ordered and saved, already provisioned: mark the service Active (' . $e->getMessage() . ')');
    }
    return 'success';
}

function dcxv_SuspendAccount(array $params)
{
    return dcxv_run(function () use ($params) {
        $r = dcxv_set($params, 'SuspendAccount', ['blocked' => true]);
        if (!isset($r['blocked'], $r['blocked_reason']) || $r['blocked'] !== true || $r['blocked_reason'] !== 'client_lock') {
            throw new DcxvError('DCXV did not confirm the lock (blocked: ' . json_encode(isset($r['blocked']) ? $r['blocked'] : null) . ', reason: ' . (isset($r['blocked_reason']) ? $r['blocked_reason'] : '') . ')');
        }
        return 'success';
    });
}

function dcxv_UnsuspendAccount(array $params)
{
    return dcxv_run(function () use ($params) {
        $r = dcxv_set($params, 'UnsuspendAccount', ['blocked' => false]);
        if (!isset($r['blocked']) || $r['blocked'] !== false) {
            throw new DcxvError('DCXV did not confirm the unlock (blocked: ' . json_encode(isset($r['blocked']) ? $r['blocked'] : null) . ', reason: ' . (isset($r['blocked_reason']) ? $r['blocked_reason'] : '') . ')');
        }
        return 'success';
    });
}

function dcxv_TerminateAccount(array $params)
{
    return dcxv_run(function () use ($params) {
        // nothing was ever ordered for this service: nothing to remove
        if (dcxv_field_any($params, DCXV_FIELD_ID) === '' && dcxv_field_any($params, DCXV_FIELD_ORDER_KEY) === '') {
            return 'success';
        }
        $id = dcxv_server_id($params);
        $p = dcxv_product($params);
        $removing = false;
        $ours = !empty($p['blocked']) && isset($p['blocked_reason']) && $p['blocked_reason'] === 'client_lock';
        // re-lock on failure when we unlock now, or when an earlier failed Terminate left a suspended service unlocked
        $unlocked = $ours || (empty($p['blocked']) && dcxv_param($params, 'status', 'domainstatus') === 'Suspended');
        try {
            if ($ours) {
                // DCXV refuses to remove a locked server: lift our own suspend first (that starts the VM); a lost answer may have unlocked it
                try {
                    dcxv_set($params, 'TerminateAccount:unlock', ['blocked' => false]);
                } catch (DcxvErrAnswer $e) {
                    // DCXV said no: the server is still locked
                    $unlocked = false;
                    throw $e;
                }
            }
            $removing = true;
            $data = dcxv_gql($params, 'productRem', DCXV_M_REM, ['id' => $id]);
            $ok = isset($data['productRem']) ? $data['productRem'] : null;
            if ($ok === false) {
                $why = !empty($p['blocked']) && !$ours ? 'locked by DCXV: ' . $p['blocked_reason'] : 'locked by DCXV or under a minimum term';
                throw new DcxvError('DCXV refused to remove server ' . $id . ' (' . $why . ')');
            }
            if ($ok !== true) {
                throw new DcxvError(DCXV_REFUSED);
            }
        } catch (DcxvError $e) {
            // no answer to the removal (a 504 after api-my removed it): its outcome is unknown
            $unknown = $removing && $e instanceof DcxvNoAnswer;
            $head = $unknown ? 'Removal outcome unknown, check DCXV (' . $e->getMessage() . ')' : 'Server not removed: ' . $e->getMessage();
            if (!$unlocked) {
                throw new DcxvError($head . ($unknown ? '; ' . dcxv_gone($params, $id) : ''));
            }
            // a suspended customer must not keep a running server because removal failed
            try {
                dcxv_set($params, 'TerminateAccount:relock', ['blocked' => true]);
                $after = 'it was locked again (still suspended)';
            } catch (DcxvError $e2) {
                // a removal whose answer was lost may have gone through
                $after = 're-lock failed (' . $e2->getMessage() . '), ' . dcxv_gone($params, $id);
            }
            throw new DcxvError($head . '; ' . $after);
        }
        dcxv_prop_save($params, [DCXV_FIELD_ID => '', DCXV_FIELD_LINK => '', DCXV_FIELD_ORDER_KEY => '', 'Dedicated IP' => '', 'Password' => '']);
        dcxv_field_clear_all($params);
        return 'success';
    });
}

// productSet upgrade key => module option; the disk first, the step DCXV refuses most (size, funds)
const DCXV_UPGRADES = ['hdd' => 'Disk GB', 'cores' => 'vCPU', 'ram' => 'RAM GB', 'ipcnt' => 'IPv4'];

function dcxv_ChangePackage(array $params)
{
    return dcxv_run(function () use ($params) {
        $p = dcxv_product($params);
        if (isset($p['vid']) && (int) $p['vid'] !== dcxv_opt($params, 'Cluster')) {
            throw new DcxvError('Moving a server to another cluster is not supported; only vCPU / RAM / Disk / IPv4 change');
        }
        if (isset($p['backup']) && (int) $p['backup'] !== dcxv_opt($params, 'Backups')) {
            throw new DcxvError('Backups differ (DCXV ' . (int) $p['backup'] . ', product ' . dcxv_opt($params, 'Backups') . '): change backups in DCXV; nothing was changed');
        }
        $hdd = isset($p['hdd']) ? (int) $p['hdd'] : 0;
        if (dcxv_opt($params, 'Disk GB') < $hdd) {
            throw new DcxvError('A disk cannot shrink (now ' . $hdd . ' GB): nothing was changed');
        }
        $done = [];
        foreach (DCXV_UPGRADES as $key => $opt) {
            $want = dcxv_opt($params, $opt);
            if ($want === (int) (isset($p[$key]) ? $p[$key] : 0)) {
                continue;
            }
            try {
                dcxv_set($params, 'ChangePackage:' . $key, ['upgrade' => [$key, (string) $want]]);
            } catch (DcxvError $e) {
                throw new DcxvError($e->getMessage() . ($done ? ' (already changed: ' . implode(', ', $done) . ')' : ''));
            }
            $done[] = $key . '=' . $want;
        }
        return 'success';
    });
}

function dcxv_status(array $params)
{
    $data = dcxv_gql($params, 'productMon', DCXV_Q_MON, ['id' => dcxv_server_id($params)]);
    $p = dcxv_payload($data, 'productMon');
    $stat = json_decode(isset($p['stat']) ? (string) $p['stat'] : '', true);
    $p['power'] = is_array($stat) && isset($stat['status']) ? strtoupper((string) $stat['status']) : 'UNKNOWN';
    return $p;
}

// --- admin area

function dcxv_AdminCustomButtonArray()
{
    return ['Start' => 'aStart', 'Stop' => 'aStop', 'Reset' => 'aReset', 'Refresh from DCXV' => 'aSync', 'Re-link DCXV server' => 'aRelink'];
}

// no ret = the hypervisor call failed or the VM was not found (api-my answers no err then)
function dcxv_power_cmd(array $params, $action, $cmd)
{
    $r = dcxv_set($params, $action, ['cmd' => $cmd]);
    if (!isset($r['ret']) || $r['ret'] !== DCXV_POWER_RET[$cmd]) {
        throw new DcxvError('DCXV did not confirm ' . $cmd . ' (answer: ' . (isset($r['ret']) ? $r['ret'] : 'none') . ')');
    }
}

function dcxv_power(array $params, $cmd)
{
    return dcxv_run(function () use ($params, $cmd) {
        dcxv_power_cmd($params, $cmd, $cmd);
        return 'success';
    });
}

function dcxv_aStart(array $params)
{
    return dcxv_power($params, 'START');
}

function dcxv_aStop(array $params)
{
    return dcxv_power($params, 'STOP');
}

function dcxv_aReset(array $params)
{
    return dcxv_power($params, 'RESET');
}

function dcxv_aSync(array $params)
{
    return dcxv_run(function () use ($params) {
        $p = dcxv_product($params);
        // DCXV hides the login / IP of a server it blocked itself: a "success" would copy nothing
        if (!empty($p['blocked']) && ($p['blocked_reason'] ?? '') !== 'client_lock') {
            throw new DcxvError('DCXV has blocked this server (' . ($p['blocked_reason'] ?? '') . '): nothing to refresh');
        }
        dcxv_sync($params, $p);
        return 'success';
    });
}

// signs the id typed into "DCXV Server ID" once it is checked to be a server of this account and of no other service (a hand fix)
function dcxv_aRelink(array $params)
{
    return dcxv_run(function () use ($params) {
        $id = preg_replace('/\s+/', '', dcxv_prop_get($params, DCXV_FIELD_ID));
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) {
            throw new DcxvError('Put the DCXV server id into "' . DCXV_FIELD_ID . '" first');
        }
        try {
            $p = dcxv_product($params, (int) $id);
        } catch (DcxvError $e) {
            throw new DcxvError('DCXV server ' . $id . ' not found on this account: ' . $e->getMessage());
        }
        if (empty($p['id']) || (int) $p['id'] !== (int) $id) {
            throw new DcxvError('DCXV server ' . $id . ' not found on this account');
        }
        $holder = dcxv_id_holder($params, $id);
        if ($holder) {
            throw new DcxvError('DCXV server ' . $id . ' already belongs to WHMCS service ' . $holder);
        }
        dcxv_prop_save($params, [DCXV_FIELD_ID => $id, DCXV_FIELD_LINK => dcxv_link_sig($params, $id)]);
        dcxv_admin_only($params);
        return 'success';
    });
}

function dcxv_AdminServicesTabFields(array $params)
{
    if (dcxv_field_any($params, DCXV_FIELD_ID) === '') {
        $pending = dcxv_pending_order($params);
        return ['DCXV' => $pending !== '' ? htmlspecialchars($pending) : 'not provisioned'];
    }
    try {
        $p = dcxv_status($params);
    } catch (Throwable $e) {
        return ['DCXV' => htmlspecialchars($e->getMessage())];
    }
    $h = function ($v) {
        return htmlspecialchars((string) $v);
    };
    return [
        'DCXV server' => $h($p['id']) . ' (' . $h($p['power']) . ')',
        'DCXV progress' => $h(isset($p['progress']) ? $p['progress'] : ''),
        'DCXV blocked' => !empty($p['blocked']) ? $h($p['blocked_reason']) : 'no',
        'DCXV paid until' => $h(dcxv_date(isset($p['next_pay']) ? $p['next_pay'] : '')),
    ];
}

// --- client area: every action is a POST form of templates/overview.tpl with the WHMCS token

function dcxv_ClientAreaAllowedFunctions()
{
    return ['cStart', 'cStop', 'cReset', 'cReinstall', 'cPtr', 'cConsole'];
}

// both sources must say Active when both are present
function dcxv_active(array $params)
{
    $model = (string) dcxv_model_attr($params, 'domainstatus');
    $param = isset($params['status']) ? (string) $params['status'] : '';
    return ($model !== '' || $param !== '') && ($model === '' || $model === 'Active') && ($param === '' || $param === 'Active');
}

function dcxv_client_guard(array $params)
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new DcxvInputError('Invalid request');
    }
    // fail closed outside WHMCS
    if (!function_exists('check_token')) {
        throw new DcxvInputError('Invalid request');
    }
    if (check_token('WHMCS.default') === false) {
        throw new DcxvInputError('Invalid request');
    }
    // DCXV still takes power commands on a server we suspended, so the WHMCS status is the gate
    if (!dcxv_active($params)) {
        throw new DcxvInputError('This service is not active');
    }
}

function dcxv_client_power(array $params, $cmd)
{
    return dcxv_client_run(function () use ($params, $cmd) {
        dcxv_client_guard($params);
        dcxv_power_cmd($params, 'client:' . $cmd, $cmd);
        return 'success';
    });
}

function dcxv_cStart(array $params)
{
    return dcxv_client_power($params, 'START');
}

function dcxv_cStop(array $params)
{
    return dcxv_client_power($params, 'STOP');
}

function dcxv_cReset(array $params)
{
    return dcxv_client_power($params, 'RESET');
}

function dcxv_cReinstall(array $params)
{
    return dcxv_client_run(function () use ($params) {
        dcxv_client_guard($params);
        if (!isset($_POST['confirm']) || $_POST['confirm'] !== '1') {
            throw new DcxvInputError('Tick the box to confirm: reinstalling erases the server');
        }
        $oid = dcxv_int(isset($_POST['oid']) ? $_POST['oid'] : '', 1, 99999999);
        $os = $oid === null ? [] : dcxv_os_list($params);
        if (!isset($os[$oid])) {
            throw new DcxvInputError('Choose an operating system from the list');
        }
        dcxv_set($params, 'client:REINSTALL', ['cmd' => 'REINSTALL', 'oid' => $oid, 'k8s' => 'NONE']);
        return 'success';
    });
}

function dcxv_cPtr(array $params)
{
    return dcxv_client_run(function () use ($params) {
        dcxv_client_guard($params);
        $ip = trim(isset($_POST['ip']) ? (string) $_POST['ip'] : '');
        $ptr = dcxv_valid_ptr(isset($_POST['ptr']) ? $_POST['ptr'] : '');
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new DcxvInputError('Invalid IP address');
        }
        if ($ptr === null) {
            throw new DcxvInputError('Invalid hostname for rDNS (e.g. mail.example.com)');
        }
        $p = dcxv_product($params);
        $mine = [];
        foreach (isset($p['ips']) && is_array($p['ips']) ? $p['ips'] : [] as $row) {
            $mine[] = isset($row['ip']) ? $row['ip'] : '';
        }
        if (!empty($p['ip'])) {
            $mine[] = $p['ip'];
        }
        if (!in_array($ip, $mine, true)) {
            throw new DcxvInputError('This IP does not belong to the server');
        }
        $r = dcxv_set($params, 'client:ptr', ['ip' => $ip, 'ptr' => $ptr]);
        if (isset($r['ret']) && $r['ret'] === 'ptr invalid') {
            throw new DcxvInputError('The rDNS hostname was not accepted');
        }
        return 'success';
    });
}

function dcxv_cConsole(array $params)
{
    return dcxv_client_run(function () use ($params) {
        dcxv_client_guard($params);
        $r = dcxv_set($params, 'client:KVM', ['cmd' => 'KVM'], ['pass', 'ret']);
        if (empty($r['ret'])) {
            throw new DcxvInputError('Console unavailable: is the server running?');
        }
        return [
            'templatefile' => 'templates/console',
            'breadcrumb' => [],
            'vars' => ['consoleUrl' => dcxv_base($params) . '/api/kvm/?payload=' . rawurlencode($r['ret'])],
        ];
    });
}

function dcxv_ClientArea(array $params)
{
    $vars = ['serviceid' => (int) $params['serviceid'], 'error' => '', 'server' => null, 'osList' => []];
    if (dcxv_param($params, 'status', 'domainstatus') === 'Terminated') {
        $vars['error'] = 'This service is terminated.';
    } elseif (dcxv_field_any($params, DCXV_FIELD_ID) === '') {
        $vars['error'] = 'Your server is being set up.';
    } else {
        try {
            $vars['server'] = dcxv_status($params);
            // the IP and password exist only once the VM is deployed: copied once, later via "Refresh from DCXV"
            if (dcxv_param($params, 'dedicatedip', 'dedicatedip') === '') {
                dcxv_sync($params, $vars['server']);
            }
            $vars['osList'] = dcxv_os_list($params);
        } catch (Throwable $e) {
            $vars['error'] = 'Server details are unavailable right now.';
        }
    }
    $vars['active'] = dcxv_active($params);
    $vars['actions'] = ['cStart' => 'Start', 'cStop' => 'Stop', 'cReset' => 'Reset', 'cConsole' => 'Open console'];
    return ['tabOverviewReplacementTemplate' => 'templates/overview.tpl', 'templateVariables' => $vars];
}

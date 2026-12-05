<?php
// Plain-PHP tests: WHMCS functions stubbed, the HTTP layer mocked. Run: see whmcs/PROJECT.md.

define('DCXV_TEST', true);
require __DIR__ . '/../modules/servers/dcxv/dcxv.php';

const KEY = 'dcxv_SECRET_api_key_0123456789';
const ROOT_PASS = 'R00t-Pass-Secret!';

$LOGS = [];
$TOKEN_CHECKS = 0;

function logModuleCall($module, $action, $request, $response, $processed, $replace)
{
    // what WHMCS does with the replace list: mask before storing
    $mask = function ($v) use ($replace) {
        $s = is_string($v) ? $v : json_encode($v);
        foreach ($replace as $r) {
            $s = str_replace($r, str_repeat('*', 8), $s);
        }
        return $s;
    };
    $GLOBALS['LOGS'][] = ['action' => $action, 'replace' => $replace, 'processed' => $processed, 'stored' => $mask($request) . $mask($response) . $mask($processed)];
}

$TOKEN_OK = null;
function check_token($ns)
{
    $GLOBALS['TOKEN_CHECKS']++;
    return $GLOBALS['TOKEN_OK'];
}

// WHMCS\Database\Capsule stub: tblconfiguration in $CONFIG; any other query goes to $DB(table, wheres, terminal op), else null; named locks in $LOCKS (held ones refuse), SQL in $SQL
$CONFIG = [];
$STALE_READS = 0;
$STALE_EXISTS = 0;
$DB = null;
$PROPS = null;
$LOCKS = [];
$SQL = [];
$UPDATES = [];
class QueryStub
{
    public $table;
    public $wheres = [];
    public function __construct($table)
    {
        $this->table = $table;
    }
    public function __call($m, $args)
    {
        if ($args && $args[0] instanceof Closure) {
            $args[0]($this);
        } else {
            $this->wheres[] = array_merge([$m], $args);
        }
        return $this;
    }
    public function value($col)
    {
        if ($this->table === 'tblconfiguration') {
            $k = $this->wheres[0][2];
            // a read that ran before a concurrent first use stored its secret
            if ($GLOBALS['STALE_READS'] > 0) {
                $GLOBALS['STALE_READS']--;
                return null;
            }
            return isset($GLOBALS['CONFIG'][$k]) ? $GLOBALS['CONFIG'][$k] : null;
        }
        return $GLOBALS['DB'] ? call_user_func($GLOBALS['DB'], $this->table, $this->wheres, $col) : null;
    }
    public function pluck($c)
    {
        return $GLOBALS['DB'] ? call_user_func($GLOBALS['DB'], $this->table, $this->wheres, 'pluck:' . $c) : [];
    }
    public function update(array $row)
    {
        if (!empty($GLOBALS['UPDATE_FAIL']) && call_user_func($GLOBALS['UPDATE_FAIL'])) {
            throw new Exception('SQLSTATE[HY000]: deadlock');
        }
        $GLOBALS['UPDATES'][] = [$this->table, $this->wheres, $row];
        return 1;
    }
    public function exists()
    {
        if ($GLOBALS['STALE_EXISTS'] > 0) {
            $GLOBALS['STALE_EXISTS']--;
            return false;
        }
        return isset($GLOBALS['CONFIG'][$this->wheres[0][2]]);
    }
    public function insert(array $row)
    {
        // like a UNIQUE / PRIMARY key on setting
        if (isset($GLOBALS['CONFIG'][$row['setting']])) {
            throw new Exception("SQLSTATE[23000]: Duplicate entry '" . $row['setting'] . "'");
        }
        $GLOBALS['CONFIG'][$row['setting']] = $row['value'];
        return true;
    }
}
class CapsuleStub
{
    public static function table($t)
    {
        return new QueryStub($t);
    }
    public static function select($sql, array $b)
    {
        $GLOBALS['SQL'][] = [$sql, $b];
        $l = 1;
        if (strpos($sql, 'GET_LOCK') !== false) {
            $l = empty($GLOBALS['LOCKS'][$b[0]]) ? 1 : 0;
        }
        return [(object) ['l' => $l]];
    }
}
class_alias('CapsuleStub', 'WHMCS\Database\Capsule');

class Props
{
    public $data = [];
    public function get($k)
    {
        return isset($this->data[$k]) ? $this->data[$k] : '';
    }
    public function save(array $v)
    {
        $this->data = array_merge($this->data, $v);
    }
}

// WHMCS exposes these as magic (Eloquent) attributes: isset() on them is false
class Model
{
    private $attrs;
    public function __construct()
    {
        $GLOBALS['PROPS'] = new Props();
        $this->attrs = ['serviceProperties' => $GLOBALS['PROPS'], 'domainstatus' => 'Active', 'dedicatedip' => ''];
    }
    public function __get($k)
    {
        return isset($this->attrs[$k]) ? $this->attrs[$k] : null;
    }
    public function __set($k, $v)
    {
        $this->attrs[$k] = $v;
    }
}

// mocked API: $ROUTES op-name => answer (array = JSON body; [status, raw] = raw); every call recorded in $CALLS
$ROUTES = [];
$CALLS = [];
dcxv_transport(function ($url, $headers, $body) {
    $req = json_decode($body, true);
    preg_match('/^\s*(?:query|mutation)[^{]*\{\s*(\w+)/', $req['query'], $m);
    $op = $m[1];
    $GLOBALS['CALLS'][] = ['url' => $url, 'headers' => $headers, 'op' => $op, 'vars' => isset($req['variables']) ? $req['variables'] : []];
    $r = isset($GLOBALS['ROUTES'][$op]) ? $GLOBALS['ROUTES'][$op] : ['data' => [$op => null]];
    if (is_callable($r)) {
        $r = $r($req);
    }
    if ($r instanceof DcxvError) {
        throw $r;
    }
    return isset($r[0]) ? $r : [200, json_encode($r)];
});

function params(array $extra = [])
{
    return array_merge([
        'serverhostname' => 'dcxv.com', 'serverpassword' => KEY, 'serviceid' => 77, 'pid' => 5, 'domain' => 'vm1.example.com',
        'configoption1' => '19', 'configoption2' => '2', 'configoption3' => '6', 'configoption4' => '120', 'configoption5' => '1', 'configoption6' => '0', 'configoption7' => '101',
        'configoptions' => [], 'customfields' => [], 'model' => new Model(),
    ], $extra);
}

function provisioned(array $extra = [])
{
    $p = params($extra);
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = '5001';
    $p['model']->serviceProperties->data[DCXV_FIELD_LINK] = dcxv_link_sig($p, 5001);
    return $p;
}

function reset_api(array $routes = [])
{
    $GLOBALS['ROUTES'] = $routes + [
        'productOS' => ['data' => ['productOS' => [['id' => 101, 'name' => 'Ubuntu 24.04'], ['id' => 102, 'name' => 'CentOS 7 EOL']]]],
        'productCalcPrice' => ['data' => ['productCalcPrice' => ['price' => 15.5, 'ok' => true, 'reason' => null, 'promo' => null]]],
        'userCanSpend' => ['data' => ['userCanSpend' => true]],
        'productOrder' => ['data' => ['productOrder' => ['id' => 5001, 'err' => null, 'next_pay' => '2027-01-05', 'ip' => '1.2.3.4', 'login' => 'root', 'pass' => ROOT_PASS]]],
        'productId' => ['data' => ['productId' => ['id' => 5001, 'vid' => 19, 'blocked' => false, 'blocked_reason' => '', 'cores' => 2, 'ram' => '6', 'hdd' => '120', 'ipcnt' => 1, 'ip' => '1.2.3.4', 'ips' => [['ip' => '1.2.3.4', 'mac' => 'aa', 'ptr' => '']], 'login' => 'root', 'pass' => ROOT_PASS]]],
        // the ret values api-my SDL/Product.js answers for a cloud VM
        'productSet' => function ($req) {
            $inp = $req['variables']['inp'];
            $rets = ['START' => 'STARTED', 'STOP' => 'STOPPED', 'RESET' => 'RESTARTED', 'REINSTALL' => 'OK', 'KVM' => 'PAYLOADsecret0123456789abcdef'];
            $ret = isset($inp['cmd']) ? $rets[$inp['cmd']] : null;
            $out = ['id' => 5001, 'err' => null, 'ret' => $ret];
            // the row api-my reads back after a lock / unlock
            if (isset($inp['blocked'])) {
                $out += ['blocked' => $inp['blocked'], 'blocked_reason' => $inp['blocked'] ? 'client_lock' : ''];
            }
            return ['data' => ['productSet' => $out]];
        },
        'productRem' => ['data' => ['productRem' => true]],
        'userMy' => ['data' => ['userMy' => ['id' => 9, 'email' => 'r@x', 'rest' => 10]]],
    ];
    $GLOBALS['CALLS'] = [];
}

// $DB serving service 77's custom field values: $rows() = [[pid, fieldname, value, updated_at], ...];
// honours the query's product filter, the non-empty filter and the newest-first order, like MySQL would
function field_rows(callable $rows)
{
    $GLOBALS['DB'] = function ($table, $wheres, $col) use ($rows) {
        if ($table !== 'tblcustomfieldsvalues as v' || $col !== 'v.value' || !in_array(['where', 'v.relid', 77], $wheres, true)) {
            return null;
        }
        $out = $rows();
        foreach ($wheres as $w) {
            if ($w[0] === 'where' && $w[1] === 'f.fieldname' && count($w) === 3) {
                $out = array_filter($out, function ($r) use ($w) {
                    return $r[1] === $w[2];
                });
            }
            if ($w[0] === 'where' && $w[1] === 'f.relid') {
                $out = array_filter($out, function ($r) use ($w) {
                    return $r[0] === $w[2];
                });
            }
            if ($w === ['whereRaw', "TRIM(v.value) <> ''"]) {
                $out = array_filter($out, function ($r) {
                    return trim($r[2]) !== '';
                });
            }
        }
        if (in_array(['orderBy', 'v.updated_at', 'desc'], $wheres, true)) {
            usort($out, function ($a, $b) {
                return $b[3] - $a[3];
            });
        }
        $out = array_values($out);
        return $out ? $out[0][2] : null;
    };
}

// this service's fields as WHMCS stores them: all on product $pid, from $props
function own_fields(Props $props, $pid = 5)
{
    field_rows(function () use ($props, $pid) {
        $rows = [];
        foreach ($props->data as $k => $v) {
            $rows[] = [$pid, $k, (string) $v, 1];
        }
        return $rows;
    });
}

function ops()
{
    return array_column($GLOBALS['CALLS'], 'op');
}

function post(array $fields)
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $fields;
}

$pass = 0;
$fail = 0;
function t($name, callable $fn)
{
    global $pass, $fail;
    reset_api();
    $GLOBALS['DB'] = null;
    $GLOBALS['TOKEN_OK'] = null;
    $GLOBALS['LOCKS'] = [];
    $GLOBALS['STALE_READS'] = 0;
    $GLOBALS['STALE_EXISTS'] = 0;
    unset($GLOBALS['UPDATE_FAIL']);
    $GLOBALS['SQL'] = [];
    $GLOBALS['UPDATES'] = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    try {
        $fn();
        $pass++;
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $fail++;
        echo "FAIL $name: " . $e->getMessage() . ' @' . $e->getLine() . "\n";
    }
}

function eq($want, $got, $msg = '')
{
    if ($want !== $got) {
        throw new Exception(($msg ? "$msg: " : '') . 'want ' . var_export($want, true) . ' got ' . var_export($got, true));
    }
}

function has($needle, $hay)
{
    if (!is_string($hay) || strpos($hay, $needle) === false) {
        throw new Exception('expected "' . $needle . '" in ' . var_export($hay, true));
    }
}

// --- connection

t('TestConnection ok sends Bearer key to /api/graphql', function () {
    eq(['success' => true, 'error' => ''], dcxv_TestConnection(params()));
    eq('https://dcxv.com/api/graphql', $GLOBALS['CALLS'][0]['url']);
    eq(true, in_array('Authorization: Bearer ' . KEY, $GLOBALS['CALLS'][0]['headers'], true));
});

t('TestConnection: rejected key (null userMy)', function () {
    reset_api(['userMy' => ['data' => ['userMy' => null]]]);
    $r = dcxv_TestConnection(params());
    eq(false, $r['success']);
    has('not accepted', $r['error']);
});

t('TestConnection: HTTP 502 and network error', function () {
    reset_api(['userMy' => [502, 'bad gateway']]);
    has('HTTP 502', dcxv_TestConnection(params())['error']);
    reset_api(['userMy' => new DcxvError('Network error contacting DCXV: timeout')]);
    has('Network error', dcxv_TestConnection(params())['error']);
});

t('access hash is used when the password is empty; no key = error, no call', function () {
    dcxv_TestConnection(params(['serverpassword' => '', 'serveraccesshash' => 'hashkey']));
    eq(true, in_array('Authorization: Bearer hashkey', $GLOBALS['CALLS'][0]['headers'], true));
    reset_api();
    has('No DCXV API key', dcxv_TestConnection(params(['serverpassword' => '']))['error']);
    eq([], ops());
});

t('hostname: empty = dcxv.com, a path / scheme is refused', function () {
    dcxv_TestConnection(params(['serverhostname' => '']));
    eq('https://dcxv.com/api/graphql', $GLOBALS['CALLS'][0]['url']);
    foreach (['evil.com/x', 'http://dcxv.com', 'user@dcxv.com', 'dcxv.com?', 'localhost'] as $h) {
        reset_api();
        has('Invalid DCXV hostname', dcxv_TestConnection(params(['serverhostname' => $h]))['error']);
        eq([], ops(), $h);
    }
});

t('GraphQL errors[] and empty body become error strings', function () {
    reset_api(['userMy' => ['errors' => [['message' => 'API key scope: read required']]]]);
    has('API key scope: read required', dcxv_TestConnection(params())['error']);
    reset_api(['userMy' => [200, '']]);
    has('Empty answer', dcxv_TestConnection(params())['error']);
});

// --- create

t('CreateAccount: price check, balance check, order, ids stored', function () {
    $p = params();
    eq('success', dcxv_CreateAccount($p));
    eq(['productOS', 'productCalcPrice', 'userCanSpend', 'productOrder'], ops());
    eq(15.5, $GLOBALS['CALLS'][2]['vars']['amount']);
    $inp = $GLOBALS['CALLS'][3]['vars']['inp'];
    eq('cloud', $inp['type']);
    eq(19, $inp['vid']);
    eq(2, $inp['cores']);
    eq('6', $inp['ram']);
    eq('120', $inp['hdd']);
    eq(1, $inp['ip']);
    eq(0, $inp['backup']);
    eq(101, $inp['oid']);
    eq('Ubuntu 24.04', $inp['os']);
    eq('vm1.example.com', $inp['hostname']);
    eq(15.5, $inp['price']);
    eq(1, preg_match('/^whmcs-77-[0-9a-f]{8}$/', $inp['idem']));
    $d = $p['model']->serviceProperties->data;
    eq('5001', $d[DCXV_FIELD_ID]);
    eq($inp['idem'], $d[DCXV_FIELD_ORDER_KEY]);
    eq('1.2.3.4', $d['Dedicated IP']);
    eq(ROOT_PASS, $d['Password']);
});

t('CreateAccount: a retry reuses the stored order key', function () {
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY] = 'whmcs-77-abcdef12';
    own_fields($p['model']->serviceProperties);
    eq('success', dcxv_CreateAccount($p));
    eq('whmcs-77-abcdef12', $GLOBALS['CALLS'][2]['vars']['inp']['idem']);
});

t('CreateAccount: configurable options override product options', function () {
    dcxv_CreateAccount(params(['configoptions' => ['vCPU' => '8', 'RAM GB' => '16', 'OS' => '101']]));
    $inp = $GLOBALS['CALLS'][3]['vars']['inp'];
    eq(8, $inp['cores']);
    eq('16', $inp['ram']);
});

t('CreateAccount: bad domain is left out (API generates a hostname)', function () {
    dcxv_CreateAccount(params(['domain' => 'bad host;rm']));
    eq(false, isset($GLOBALS['CALLS'][3]['vars']['inp']['hostname']));
});

t('CreateAccount: low balance -> error, no order', function () {
    reset_api(['userCanSpend' => ['data' => ['userCanSpend' => false]]]);
    has('balance too low', dcxv_CreateAccount(params()));
    eq(false, in_array('productOrder', ops(), true));
});

t('CreateAccount: price check refused -> its reason', function () {
    reset_api(['productCalcPrice' => ['data' => ['productCalcPrice' => ['price' => 0, 'ok' => false, 'reason' => 'unknown_vid']]]]);
    has('unknown_vid', dcxv_CreateAccount(params()));
    eq(false, in_array('productOrder', ops(), true));
});

t('CreateAccount: order err comes back as the WHMCS error, nothing stored', function () {
    reset_api(['productOrder' => ['data' => ['productOrder' => ['id' => null, 'err' => 'rate limit']]]]);
    $p = params();
    eq('DCXV: rate limit', dcxv_CreateAccount($p));
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_ID]));
    // nothing was ordered: the next try is a new order and passes the balance gate again
    eq('', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]);
});

t('L5: a null order answer = outcome unknown, the key is kept for the retry', function () {
    reset_api(['productOrder' => ['data' => ['productOrder' => null]]]);
    $p = params();
    has('outcome unknown (no answer, or the API key lacks the write + billing scope): the order key is kept, retry Create', dcxv_CreateAccount($p));
    eq(1, preg_match('/^whmcs-77-[0-9a-f]{8}$/', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]));
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_ID]));
});

t('H1: an unpaid order is removed at DCXV: key cleared, no id, "nothing ordered"', function () {
    reset_api(['productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => null]]]]);
    $p = params();
    has('balance too low for this server, nothing ordered', dcxv_CreateAccount($p));
    // read again first: still unpaid, so removed
    eq(['productOS', 'productCalcPrice', 'userCanSpend', 'productOrder', 'productId', 'productRem'], ops());
    eq(['id' => 5002], $GLOBALS['CALLS'][4]['vars']);
    eq(['id' => 5002], $GLOBALS['CALLS'][5]['vars']);
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_ID]));
    eq('', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]);
});

t('H1: an unpaid order that cannot be removed keeps id + link and says terminate', function () {
    foreach ([['data' => ['productRem' => null]], ['data' => ['productRem' => false]], new DcxvError('Network error contacting DCXV: timeout')] as $rem) {
        reset_api(['productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => '0000-00-00']]], 'productRem' => $rem]);
        $p = params();
        has('unpaid DCXV order 5002 exists and could not be removed: terminate', dcxv_CreateAccount($p));
        eq('5002', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
        eq(dcxv_link_sig($p, 5002), $p['model']->serviceProperties->data[DCXV_FIELD_LINK]);
    }
});

t('CreateAccount: already provisioned -> error, no call', function () {
    $p = provisioned();
    own_fields($p['model']->serviceProperties);
    has('DCXV server 5001 is already provisioned for this service: mark the service Active', dcxv_CreateAccount($p));
    eq([], ops());
});

t('CreateAccount: unknown / EOL / junk OS refused before ordering', function () {
    foreach (['999', '102'] as $oid) {
        reset_api();
        has('not in the DCXV catalogue', dcxv_CreateAccount(params(['configoption7' => $oid])));
        eq(['productOS'], ops(), $oid);
    }
    foreach (['', '1; DROP', '-1', '1e3', '0'] as $oid) {
        reset_api();
        has('Invalid product option "OS"', dcxv_CreateAccount(params(['configoption7' => $oid])));
        eq([], ops(), $oid);
    }
});

t('CreateAccount: invalid size options refused', function () {
    has('"vCPU"', dcxv_CreateAccount(params(['configoption2' => 'abc'])));
    has('"Disk GB"', dcxv_CreateAccount(params(['configoption4' => '5'])));
    has('"Backups"', dcxv_CreateAccount(params(['configoption6' => '31'])));
});

// --- suspend / unsuspend / terminate

t('Suspend = productSet blocked true; Unsuspend = blocked false', function () {
    eq('success', dcxv_SuspendAccount(provisioned()));
    eq(['inp' => ['blocked' => true, 'id' => 5001]], $GLOBALS['CALLS'][0]['vars']);
    reset_api();
    eq('success', dcxv_UnsuspendAccount(provisioned()));
    eq(['inp' => ['blocked' => false, 'id' => 5001]], $GLOBALS['CALLS'][0]['vars']);
    eq('productSet', $GLOBALS['CALLS'][0]['op']);
});

t('Suspend: null payload / err / not provisioned', function () {
    reset_api(['productSet' => ['data' => ['productSet' => null]]]);
    eq(DCXV_REFUSED, dcxv_SuspendAccount(provisioned()));
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'err' => 'rate limit 30']]]]);
    eq('DCXV: rate limit 30', dcxv_SuspendAccount(provisioned()));
    reset_api();
    has('no DCXV server yet', dcxv_SuspendAccount(params()));
    eq([], ops());
});

t('Terminate: productRem, fields cleared', function () {
    $p = provisioned();
    eq('success', dcxv_TerminateAccount($p));
    eq(['productId', 'productRem'], ops());
    eq(['id' => 5001], $GLOBALS['CALLS'][1]['vars']);
    eq('', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
    eq('', $p['model']->serviceProperties->data[DCXV_FIELD_LINK]);
    eq('', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]);
});

t('Terminate of a suspended service unlocks first', function () {
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]]]);
    eq('success', dcxv_TerminateAccount(provisioned()));
    eq(['productId', 'productSet', 'productRem'], ops());
    eq(false, $GLOBALS['CALLS'][1]['vars']['inp']['blocked']);
});

t('Terminate: DCXV refuses (false / null) -> error, id kept', function () {
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'abuse']]], 'productRem' => ['data' => ['productRem' => false]]]);
    $p = provisioned();
    has('abuse', dcxv_TerminateAccount($p));
    eq(['productId', 'productRem'], ops());
    eq('5001', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
    reset_api(['productRem' => ['data' => ['productRem' => null]]]);
    eq('Server not removed: ' . DCXV_REFUSED, dcxv_TerminateAccount(provisioned()));
});

// --- change package

t('ChangePackage upgrades only what changed', function () {
    eq('success', dcxv_ChangePackage(provisioned(['configoption2' => '4', 'configoption4' => '200'])));
    eq(['productId', 'productSet', 'productSet'], ops());
    // the disk first: the step most likely refused (funds, size) runs before anything else changed
    eq(['hdd', '200'], $GLOBALS['CALLS'][1]['vars']['inp']['upgrade']);
    eq(['cores', '4'], $GLOBALS['CALLS'][2]['vars']['inp']['upgrade']);
});

t('ChangePackage: no change = no upgrade call', function () {
    eq('success', dcxv_ChangePackage(provisioned()));
    eq(['productId'], ops());
});

t('ChangePackage: API error surfaces with what already changed', function () {
    reset_api(['productSet' => function ($req) {
        return ['data' => ['productSet' => $req['variables']['inp']['upgrade'][0] === 'ram' ? ['id' => 5001, 'err' => 'please refill balance'] : ['id' => 5001, 'ret' => null]]];
    }]);
    $r = dcxv_ChangePackage(provisioned(['configoption2' => '4', 'configoption3' => '8', 'configoption4' => '200']));
    has('please refill balance', $r);
    has('hdd=200, cores=4', $r);
});

t('ChangePackage: other cluster refused', function () {
    has('another cluster', dcxv_ChangePackage(provisioned(['configoption1' => '16'])));
    eq(['productId'], ops());
});

// --- client area

t('client power: POST + token + Active required', function () {
    has('Invalid request', dcxv_cStart(provisioned()));
    eq([], ops());
    post([]);
    $sus = provisioned();
    $sus['model']->domainstatus = 'Suspended';
    has('not active', dcxv_cStart($sus));
    has('not active', dcxv_cStart(provisioned(['status' => 'Suspended'])));
    eq([], ops());
    $before = $GLOBALS['TOKEN_CHECKS'];
    eq('success', dcxv_cStop(provisioned()));
    eq($before + 1, $GLOBALS['TOKEN_CHECKS']);
    eq(['inp' => ['cmd' => 'STOP', 'id' => 5001]], $GLOBALS['CALLS'][0]['vars']);
});

t('cPtr valid: productSet ip + ptr (trailing dot, case folded)', function () {
    post(['ip' => '1.2.3.4', 'ptr' => 'Mail.Example.com.']);
    eq('success', dcxv_cPtr(provisioned()));
    eq(['ip' => '1.2.3.4', 'ptr' => 'mail.example.com', 'id' => 5001], $GLOBALS['CALLS'][1]['vars']['inp']);
});

t('cPtr rejects bad names and foreign / bad IPs without a write', function () {
    foreach (['', 'a b.com', 'x.com/../', '-bad.com', 'bad-.com', '1.2.3.4', str_repeat('a', 64) . '.com', "mail.example.com\nx.com", '<script>.com'] as $ptr) {
        reset_api();
        post(['ip' => '1.2.3.4', 'ptr' => $ptr]);
        has('Invalid hostname', dcxv_cPtr(provisioned()));
        eq([], ops(), var_export($ptr, true));
    }
    foreach (['1.2.3.5', '999.1.1.1', 'abc', '::1'] as $ip) {
        reset_api();
        post(['ip' => $ip, 'ptr' => 'mail.example.com']);
        $r = dcxv_cPtr(provisioned());
        eq(false, in_array('productSet', ops(), true), $ip);
        eq(true, strpos($r, 'Invalid IP') !== false || strpos($r, 'does not belong') !== false, $ip . ': ' . $r);
    }
});

t('cPtr: API answers ptr invalid -> error', function () {
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'ret' => 'ptr invalid']]]]);
    post(['ip' => '1.2.3.4', 'ptr' => 'mail.example.com']);
    eq('The rDNS hostname was not accepted', dcxv_cPtr(provisioned()));
});

t('cReinstall valid: REINSTALL + oid + k8s NONE', function () {
    post(['oid' => '101', 'confirm' => '1']);
    eq('success', dcxv_cReinstall(provisioned()));
    eq(['cmd' => 'REINSTALL', 'oid' => 101, 'k8s' => 'NONE', 'id' => 5001], $GLOBALS['CALLS'][1]['vars']['inp']);
});

t('cReinstall rejects missing confirm, junk / unknown / EOL OS', function () {
    post(['oid' => '101']);
    has('confirm', dcxv_cReinstall(provisioned()));
    eq([], ops());
    foreach (['1; DROP TABLE', '', '-5', '999', '102', '101.5'] as $oid) {
        reset_api();
        post(['oid' => $oid, 'confirm' => '1']);
        has('Choose an operating system', dcxv_cReinstall(provisioned()));
        eq(false, in_array('productSet', ops(), true), $oid);
    }
});

t('cConsole: template with the api-kvm URL, payload masked in the log', function () {
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'ret' => 'PAY/LOAD+==']]]]);
    post([]);
    $r = dcxv_cConsole(provisioned());
    eq('templates/console', $r['templatefile']);
    eq('https://dcxv.com/api/kvm/?payload=PAY%2FLOAD%2B%3D%3D', $r['vars']['consoleUrl']);
    $last = end($GLOBALS['LOGS']);
    eq(true, in_array('PAY/LOAD+==', $last['replace'], true), 'console payload in the replace list');
    // a payload json_encode leaves unchanged, so a missing mask would show in the stored text
    reset_api();
    post([]);
    dcxv_cConsole(provisioned());
    $last = end($GLOBALS['LOGS']);
    eq(false, strpos($last['stored'], 'PAYLOADsecret0123456789abcdef') !== false, 'console payload logged');
    has('********', $last['stored']);
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'ret' => null]]]]);
    has('Console unavailable', dcxv_cConsole(provisioned()));
});

t('ClientArea: status vars, OS list, first sync', function () {
    reset_api(['productMon' => ['data' => ['productMon' => ['id' => 5001, 'stat' => '{"status":"running"}', 'ip' => '1.2.3.4', 'pass' => ROOT_PASS, 'login' => 'root']]]]);
    $p = provisioned();
    $r = dcxv_ClientArea($p);
    eq('templates/overview.tpl', $r['tabOverviewReplacementTemplate']);
    eq('RUNNING', $r['templateVariables']['server']['power']);
    eq([101 => 'Ubuntu 24.04'], $r['templateVariables']['osList']);
    eq('1.2.3.4', $p['model']->serviceProperties->data['Dedicated IP']);
    // a service that has its IP already (model attribute, no dedicatedip param) is not rewritten
    reset_api(['productMon' => ['data' => ['productMon' => ['id' => 5001, 'stat' => '{}', 'ip' => '9.9.9.9']]]]);
    $q = provisioned();
    $q['model']->dedicatedip = '1.2.3.4';
    dcxv_ClientArea($q);
    eq(false, isset($q['model']->serviceProperties->data['Dedicated IP']));
    eq(true, dcxv_ClientArea($q)['templateVariables']['active']);
    reset_api(['productMon' => ['data' => ['productMon' => null]]]);
    eq('Server details are unavailable right now.', dcxv_ClientArea(provisioned())['templateVariables']['error']);
});

t('admin buttons call the right commands', function () {
    eq('success', dcxv_aReset(provisioned()));
    eq('RESET', $GLOBALS['CALLS'][0]['vars']['inp']['cmd']);
    reset_api();
    eq('success', dcxv_aSync(provisioned()));
    eq(['productId'], ops());
});

t('Refresh of a server DCXV blocked itself fails, client_lock still syncs', function () {
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'unpaid']]]]);
    $p = provisioned();
    has('blocked this server (unpaid)', dcxv_aSync($p));
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock', 'ip' => '5.6.7.8']]]]);
    $p = provisioned();
    eq('success', dcxv_aSync($p));
    eq('5.6.7.8', $p['model']->serviceProperties->data['Dedicated IP']);
});

t('a raw "DCXV Server ID" is escaped in the Create error', function () {
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = '<b>x';
    own_fields($p['model']->serviceProperties);
    has('&lt;b&gt;x; terminate it first', dcxv_CreateAccount($p));
});

// --- critic round 1

t('H2: a retry with a stored order key skips the balance gate and reuses the key', function () {
    reset_api(['userCanSpend' => ['data' => ['userCanSpend' => false]]]);
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY] = 'whmcs-77-abcdef12';
    own_fields($p['model']->serviceProperties);
    eq('success', dcxv_CreateAccount($p));
    eq(false, in_array('userCanSpend', ops(), true));
    eq('whmcs-77-abcdef12', $GLOBALS['CALLS'][2]['vars']['inp']['idem']);
    eq('5001', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
});

t('H2: a null order answer keeps the key (the order may exist)', function () {
    reset_api(['productOrder' => ['data' => ['productOrder' => null]]]);
    $p = params();
    dcxv_CreateAccount($p);
    eq(1, preg_match('/^whmcs-77-/', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]));
});

t('H3: removal refused after the unlock -> re-locked, both reported', function () {
    reset_api([
        'productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]],
        'productRem' => ['data' => ['productRem' => null]],
    ]);
    $r = dcxv_TerminateAccount(provisioned());
    eq(['productId', 'productSet', 'productRem', 'productSet'], ops());
    eq(true, $GLOBALS['CALLS'][3]['vars']['inp']['blocked']);
    has('not removed', $r);
    has('locked again', $r);
});

t('H3: re-lock failing is reported too', function () {
    reset_api([
        'productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]],
        'productRem' => ['data' => ['productRem' => false]],
        'productSet' => function ($req) {
            return ['data' => ['productSet' => $req['variables']['inp']['blocked'] ? ['id' => 5001, 'err' => 'rate limit 40'] : ['id' => 5001]]];
        },
    ]);
    $r = dcxv_TerminateAccount(provisioned());
    has('not removed', $r);
    has('re-lock failed', $r);
    has('rate limit 40', $r);
});

t('M1: a smaller disk is refused before any change', function () {
    has('cannot shrink', dcxv_ChangePackage(provisioned(['configoption2' => '4', 'configoption4' => '100'])));
    eq(['productId'], ops());
});

t('M3: an id the module did not write is refused; admin re-link signs it after a check', function () {
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = '6000';
    has('not set by this module', dcxv_SuspendAccount($p));
    eq([], ops());
    has('not set by this module', dcxv_TerminateAccount($p));
    eq([], ops());
    $p['model']->serviceProperties->data[DCXV_FIELD_LINK] = dcxv_link_sig(params(), 5001);
    has('not set by this module', dcxv_SuspendAccount($p));
    // re-link: the id must exist on the account
    reset_api(['productId' => function ($req) {
        return ['data' => ['productId' => ['id' => $req['variables']['id']]]];
    }]);
    eq('success', dcxv_aRelink($p));
    eq(['productId'], ops());
    eq(6000, $GLOBALS['CALLS'][0]['vars']['id']);
    eq(dcxv_link_sig($p, 6000), $p['model']->serviceProperties->data[DCXV_FIELD_LINK]);
    reset_api(['productId' => ['data' => ['productId' => null]]]);
    $q = params();
    $q['model']->serviceProperties->data[DCXV_FIELD_ID] = '6001';
    has('not found', dcxv_aRelink($q));
    eq(false, isset($q['model']->serviceProperties->data[DCXV_FIELD_LINK]));
});

t('M3: the link is bound to the service id', function () {
    $p = provisioned();
    $p['serviceid'] = 78;
    has('not set by this module', dcxv_SuspendAccount($p));
});

t('M4: power without the expected ret is a failure', function () {
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'ret' => null]]]]);
    has('did not confirm', dcxv_aStart(provisioned()));
    post([]);
    eq(false, dcxv_cStop(provisioned()) === 'success');
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'ret' => 'STOPPED']]]]);
    has('did not confirm', dcxv_aStart(provisioned()));
});

t('client errors are generic; local input errors stay readable', function () {
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'err' => 'cant find VM5001, ask support']]]]);
    post([]);
    $r = dcxv_cStart(provisioned());
    eq(false, strpos($r, 'VM5001') !== false);
    eq(false, stripos($r, 'dcxv') !== false);
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'ret' => 'ptr invalid']]]]);
    post(['ip' => '1.2.3.4', 'ptr' => 'mail.example.com']);
    eq(false, stripos(dcxv_cPtr(provisioned()), 'dcxv') !== false);
    post(['ip' => '1.2.3.4', 'ptr' => 'bad host']);
    has('Invalid hostname', dcxv_cPtr(provisioned()));
    // the admin side keeps the detail
    reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001, 'err' => 'cant find VM5001, ask support']]]]);
    has('VM5001', dcxv_aStart(provisioned()));
});

t('a PHP Error inside a function is caught', function () {
    reset_api(['userCanSpend' => function () {
        throw new TypeError('boom');
    }]);
    has('boom', dcxv_CreateAccount(params()));
});

t('local limits follow DCXV calcPrice: IPv4 1..5, backups 0..30, disk 20..7000', function () {
    has('"IPv4"', dcxv_CreateAccount(params(['configoption5' => '6'])));
    has('"Backups"', dcxv_CreateAccount(params(['configoption6' => '31'])));
    has('"Disk GB"', dcxv_CreateAccount(params(['configoption4' => '19'])));
    has('"vCPU"', dcxv_CreateAccount(params(['configoption2' => '97'])));
});

// --- critic round 2

t('M-A: an order err with a reused key keeps the key (an earlier lost answer may hold an order)', function () {
    foreach (['rate limit', 'price_changed'] as $err) {
        reset_api(['productOrder' => ['data' => ['productOrder' => ['id' => null, 'err' => $err]]]]);
        $p = params();
        $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY] = 'whmcs-77-abcdef12';
        own_fields($p['model']->serviceProperties);
        $r = dcxv_CreateAccount($p);
        has('DCXV: ' . $err, $r);
        has('an earlier attempt may have placed order key whmcs-77-abcdef12: check DCXV, then Re-link', $r);
        eq('whmcs-77-abcdef12', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY], $err);
    }
});

t('M-B: the link secret is random, made once, stored; an API key rotation keeps the link', function () {
    $GLOBALS['CONFIG'] = [];
    $p = provisioned();
    $s = $GLOBALS['CONFIG'][DCXV_LINK_SETTING];
    eq(1, preg_match('/^[0-9a-f]{64}$/', $s));
    provisioned();
    eq($s, $GLOBALS['CONFIG'][DCXV_LINK_SETTING], 'not regenerated');
    eq(false, strpos(dcxv_link_sig($p, 5001), KEY) !== false);
    eq('success', dcxv_SuspendAccount(array_merge($p, ['serverpassword' => 'dcxv_ROTATED_key'])));
    // a link signed with another secret is refused
    $GLOBALS['CONFIG'][DCXV_LINK_SETTING] = str_repeat('b', 64);
    has('not set by this module', dcxv_SuspendAccount($p));
    // no readable / storable secret: fail closed
    $GLOBALS['CONFIG'][DCXV_LINK_SETTING] = 'short';
    reset_api();
    has('link secret', dcxv_SuspendAccount($p));
    eq([], ops());
    unset($GLOBALS['CONFIG'][DCXV_LINK_SETTING]);
});

t('M-B: re-link refuses an id another service holds', function () {
    $seen = null;
    $GLOBALS['DB'] = function ($table, $wheres, $col) use (&$seen) {
        $seen = [$table, $wheres, $col];
        return 91;
    };
    reset_api(['productId' => function ($req) {
        return ['data' => ['productId' => ['id' => $req['variables']['id']]]];
    }]);
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = '6000';
    has('already belongs to WHMCS service 91', dcxv_aRelink($p));
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_LINK]));
    eq('tblcustomfieldsvalues as v', $seen[0]);
    eq('v.relid', $seen[2]);
    eq(true, in_array(['whereRaw', "REPLACE(REPLACE(REPLACE(REPLACE(v.value, ' ', ''), '\\t', ''), '\\n', ''), '\\r', '') = ?", ['6000']], $seen[1], true));
    eq(true, in_array(['whereNotIn', 'h.domainstatus', ['Terminated', 'Cancelled']], $seen[1], true));
    eq(true, in_array(['join', 'tblhosting as h', 'h.id', '=', 'v.relid'], $seen[1], true));
    eq(true, in_array(['where', 'v.relid', '!=', 77], $seen[1], true));
    eq(true, in_array(['where', 'f.fieldname', DCXV_FIELD_ID], $seen[1], true));
    // nobody else holds it: signed
    $GLOBALS['DB'] = function () {
        return null;
    };
    eq('success', dcxv_aRelink($p));
    eq(dcxv_link_sig($p, 6000), $p['model']->serviceProperties->data[DCXV_FIELD_LINK]);
});

t('L3: a password with " and \\ is masked in its JSON-escaped form too', function () {
    $pw = 'a"b\\c/d-' . "\xc3\xa9";
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'pass' => $pw, 'ip' => '1.2.3.4']]]]);
    dcxv_aSync(provisioned());
    $last = end($GLOBALS['LOGS']);
    foreach ([$pw, 'a\\"b\\\\c', 'c\\/d', '\\u00e9'] as $form) {
        eq(false, strpos($last['stored'], $form) !== false, 'stored ' . $form);
    }
    has('********', $last['stored']);
});

t('L4: check_token answering false refuses the client action', function () {
    post([]);
    $GLOBALS['TOKEN_OK'] = false;
    has('Invalid request', dcxv_cStop(provisioned()));
    eq([], ops());
});

t('M1: re-lock answering null (production) after a lost removal, productId null = unknown, check DCXV', function () {
    $n = 0;
    $routes = [
        'productId' => function () use (&$n) {
            // first read: the locked server; after the lost removal: gone (production answers null)
            return ['data' => ['productId' => $n++ === 0 ? ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock'] : null]];
        },
        'productRem' => new DcxvError('Network error contacting DCXV: timeout'),
        'productSet' => function ($req) {
            return ['data' => ['productSet' => $req['variables']['inp']['blocked'] ? null : ['id' => 5001]]];
        },
    ];
    reset_api($routes);
    $r = dcxv_TerminateAccount(provisioned());
    eq(['productId', 'productSet', 'productRem', 'productSet', 'productId'], ops());
    has('unknown whether it was removed, check DCXV', $r);
    eq(false, strpos($r, 'RUNNING') !== false);
    // DCXV says no server: removed
    $n = 0;
    $routes['productId'] = function () use (&$n) {
        return $n++ === 0 ? ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]] : ['errors' => [['message' => 'no server by ID: 5001']]];
    };
    reset_api($routes);
    has('server already removed', dcxv_TerminateAccount(provisioned()));
    // still there and still locked: not "RUNNING"
    $routes['productId'] = ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]];
    reset_api($routes);
    $r = dcxv_TerminateAccount(provisioned());
    has('still locked (client_lock)', $r);
    eq(false, strpos($r, 'RUNNING') !== false);
    // still there, unblocked: RUNNING
    $n = 0;
    $routes['productId'] = function () use (&$n) {
        return ['data' => ['productId' => ['id' => 5001, 'blocked' => $n++ === 0, 'blocked_reason' => $n === 1 ? 'client_lock' : '']]];
    };
    reset_api($routes);
    has('the server still exists and is RUNNING', dcxv_TerminateAccount(provisioned()));
    // no answer to that read: unknown, not RUNNING
    $n = 0;
    $routes['productId'] = function () use (&$n) {
        return $n++ === 0 ? ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]] : [504, ''];
    };
    reset_api($routes);
    $r = dcxv_TerminateAccount(provisioned());
    has('unknown whether it was removed', $r);
    eq(false, strpos($r, 'RUNNING') !== false);
});

// --- critic round 3

t('H1: Create runs under a per-service named lock, released after; a held lock refuses with no call', function () {
    eq('success', dcxv_CreateAccount(params()));
    eq(['SELECT GET_LOCK(MD5(CONCAT(DATABASE(), ?)), 0) l', [':dcxv-create-77']], $GLOBALS['SQL'][0]);
    eq(['SELECT RELEASE_LOCK(MD5(CONCAT(DATABASE(), ?))) l', [':dcxv-create-77']], end($GLOBALS['SQL']));
    // released on an error too
    reset_api(['productOrder' => ['data' => ['productOrder' => null]]]);
    $GLOBALS['SQL'] = [];
    dcxv_CreateAccount(params());
    eq('SELECT RELEASE_LOCK(MD5(CONCAT(DATABASE(), ?))) l', end($GLOBALS['SQL'])[0]);
    reset_api();
    $GLOBALS['SQL'] = [];
    $GLOBALS['LOCKS'][':dcxv-create-77'] = true;
    has('Another Create of this service is running', dcxv_CreateAccount(params()));
    eq([], ops());
    eq(1, count($GLOBALS['SQL']), 'nothing to release');
});

t('H1: the order key and server id are read from the DB, not the cached properties', function () {
    $db = [DCXV_FIELD_ORDER_KEY => 'whmcs-77-0123abcd', DCXV_FIELD_ID => '', DCXV_FIELD_LINK => ''];
    $GLOBALS['DB'] = function ($table, $wheres, $col) use (&$db) {
        foreach ($wheres as $w) {
            if ($w[0] === 'where' && $w[1] === 'f.fieldname' && count($w) === 3 && in_array(['where', 'v.relid', 77], $wheres, true)) {
                return $db[$w[2]];
            }
        }
        return null;
    };
    $p = params();
    eq('success', dcxv_CreateAccount($p));
    eq('whmcs-77-0123abcd', $GLOBALS['CALLS'][2]['vars']['inp']['idem']);
    eq(false, in_array('userCanSpend', ops(), true));
    // another Create stored an id meanwhile: refused, no call
    reset_api();
    $db[DCXV_FIELD_ID] = '5001';
    has('Already provisioned as DCXV server 5001', dcxv_CreateAccount(params()));
    eq([], ops());
});

t('H2: an unlock that fails (504 after DCXV unlocked) is followed by a re-lock', function () {
    reset_api([
        'productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]],
        'productSet' => function ($req) {
            return $req['variables']['inp']['blocked'] ? ['data' => ['productSet' => ['id' => 5001]]] : [504, 'gateway timeout'];
        },
    ]);
    $r = dcxv_TerminateAccount(provisioned());
    eq(['productId', 'productSet', 'productSet'], ops());
    eq(true, $GLOBALS['CALLS'][2]['vars']['inp']['blocked']);
    has('HTTP 504', $r);
    has('locked again', $r);
});

t('H2: a retry on a Suspended service left unlocked re-locks after a failed removal', function () {
    reset_api(['productRem' => ['data' => ['productRem' => false]]]);
    $r = dcxv_TerminateAccount(provisioned(['status' => 'Suspended']));
    eq(['productId', 'productRem', 'productSet'], ops());
    eq(true, $GLOBALS['CALLS'][2]['vars']['inp']['blocked']);
    has('locked again', $r);
    // an Active service is not locked
    reset_api(['productRem' => ['data' => ['productRem' => false]]]);
    dcxv_TerminateAccount(provisioned());
    eq(['productId', 'productRem'], ops());
});

t('M1: a stored key not made for this service is replaced by a fresh one', function () {
    foreach (['whmcs-78-abcdef12', 'whmcs-77-ABCDEF12', 'other-key-123456'] as $k) {
        reset_api();
        $p = params();
        $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY] = $k;
        own_fields($p['model']->serviceProperties);
        eq('success', dcxv_CreateAccount($p));
        eq(true, in_array('userCanSpend', ops(), true), $k);
        eq(1, preg_match('/^whmcs-77-[0-9a-f]{8}$/', $GLOBALS['CALLS'][3]['vars']['inp']['idem']), $k);
    }
});

t('M1: an ordered id another service holds is not signed', function () {
    $GLOBALS['DB'] = function ($table, $wheres, $col) {
        return in_array(['where', 'v.relid', '!=', 77], $wheres, true) ? 90 : null;
    };
    $p = params();
    has('WHMCS service 90 already holds', dcxv_CreateAccount($p));
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_ID]));
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_LINK]));
});

t('M1: Create makes the module fields admin-only', function () {
    dcxv_CreateAccount(params());
    eq(true, count($GLOBALS['UPDATES']) > 0);
    list($table, $wheres, $row) = end($GLOBALS['UPDATES']);
    eq('tblcustomfields', $table);
    eq(['adminonly' => 'on'], $row);
    eq(true, in_array(['where', 'relid', 5], $wheres, true));
    foreach ([DCXV_FIELD_ID, DCXV_FIELD_LINK, DCXV_FIELD_ORDER_KEY] as $n) {
        eq(true, in_array(['orWhere', 'fieldname', $n], $wheres, true), $n);
        eq(true, in_array(['orWhere', 'fieldname', 'like', $n . '|%'], $wheres, true), 'L2: ' . $n . '|label');
    }
});

t('M2: a Backups change is refused, not reported as done', function () {
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'vid' => 19, 'cores' => 2, 'ram' => '6', 'hdd' => '120', 'ipcnt' => 1, 'backup' => 0]]]]);
    has('change backups in DCXV', dcxv_ChangePackage(provisioned(['configoption6' => '4', 'configoption2' => '4'])));
    eq(['productId'], ops());
    eq(1, preg_match('/\bbackup\b/', DCXV_Q_PRODUCT));
    reset_api(['productId' => ['data' => ['productId' => ['id' => 5001, 'vid' => 19, 'cores' => 2, 'ram' => '6', 'hdd' => '120', 'ipcnt' => 1, 'backup' => 4]]]]);
    eq('success', dcxv_ChangePackage(provisioned(['configoption6' => '4'])));
});

t('L1: no new link secret while DCXV links are stored', function () {
    $GLOBALS['CONFIG'] = [];
    $GLOBALS['DB'] = function ($table, $wheres, $col) {
        return in_array(['where', 'v.value', '!=', ''], $wheres, true) ? 12 : null;
    };
    has('restore it', dcxv_CreateAccount(params()));
    eq(false, isset($GLOBALS['CONFIG'][DCXV_LINK_SETTING]));
    eq(false, in_array('productOrder', ops(), true), 'L2: the secret is checked before ordering');
});

t('L3: logModuleCall gets null as the processed value', function () {
    dcxv_TestConnection(params());
    eq(null, end($GLOBALS['LOGS'])['processed']);
});

t('L5: paid until shown as a date', function () {
    eq('2027-01-05', dcxv_date('1799107200'));
    eq('2027-01-05', dcxv_date('1799107200000'));
    eq('2027-01-05', dcxv_date('2027-01-05T00:00:00.000Z'));
    eq('', dcxv_date(null));
    reset_api(['productMon' => ['data' => ['productMon' => ['id' => 5001, 'stat' => '{}', 'next_pay' => 1799107200]]]]);
    eq('2027-01-05', dcxv_AdminServicesTabFields(provisioned())['DCXV paid until']);
});

// --- critic round 4

t('H2 / 1: after a product change the id and order key of the old product still count (newest non-empty)', function () {
    // product 5 had the id + link + key; the service is now on product 6 with empty fields (WHMCS did not carry them over)
    $link = dcxv_link_sig(params(), 5001);
    field_rows(function () use ($link) {
        return [[5, DCXV_FIELD_ID, '5001', 1], [5, DCXV_FIELD_LINK, $link, 1], [6, DCXV_FIELD_ID, '', 9], [6, DCXV_FIELD_LINK, '', 9]];
    });
    $p = params(['pid' => 6]);
    has('DCXV server 5001 is already provisioned for this service: mark the service Active', dcxv_CreateAccount($p));
    eq([], ops());
    // Suspend / Terminate find the id too
    eq('success', dcxv_SuspendAccount($p));
    eq(5001, $GLOBALS['CALLS'][0]['vars']['inp']['id']);
    // a key on the old product, no id anywhere: reused, no second order key / balance gate
    reset_api();
    field_rows(function () {
        return [[5, DCXV_FIELD_ORDER_KEY, 'whmcs-77-0badc0de', 1], [6, DCXV_FIELD_ORDER_KEY, '', 9]];
    });
    eq('success', dcxv_CreateAccount(params(['pid' => 6])));
    eq('whmcs-77-0badc0de', $GLOBALS['CALLS'][2]['vars']['inp']['idem']);
    eq(false, in_array('userCanSpend', ops(), true));
    // the newest non-empty value wins
    eq('7002', (function () {
        field_rows(function () {
            return [[5, DCXV_FIELD_ID, '7001', 1], [6, DCXV_FIELD_ID, '7002', 5], [7, DCXV_FIELD_ID, '', 9]];
        });
        return dcxv_field_db(params(), DCXV_FIELD_ID);
    })());
});

t('1: Terminate empties the module fields of this service on every product', function () {
    $GLOBALS['DB'] = function ($table, $wheres, $col) {
        return $col === 'pluck:id' ? [11, 12, 13, 21] : null;
    };
    eq('success', dcxv_TerminateAccount(provisioned()));
    list($table, $wheres, $row) = end($GLOBALS['UPDATES']);
    eq('tblcustomfieldsvalues', $table);
    eq(['value' => ''], $row);
    eq(true, in_array(['where', 'relid', 77], $wheres, true));
    eq(true, in_array(['whereIn', 'fieldid', [11, 12, 13, 21]], $wheres, true));
});

t('2: a stored order key without an id: admin tab and Terminate point at Create', function () {
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY] = 'whmcs-77-abcdef12';
    $msg = 'an order may exist under key whmcs-77-abcdef12: run Create again to recover it, or check DCXV';
    eq(['DCXV' => $msg], dcxv_AdminServicesTabFields($p));
    has($msg, dcxv_TerminateAccount($p));
    eq([], ops());
    eq(['DCXV' => 'not provisioned'], dcxv_AdminServicesTabFields(params()));
    // L5: nothing ever ordered: Terminate is a no-op success
    eq('success', dcxv_TerminateAccount(params()));
    eq([], ops());
});

t('3: a transport error or non-200 on productOrder = outcome unknown, key kept', function () {
    foreach ([[504, 'gateway timeout'], new DcxvError('Network error contacting DCXV: timeout'), [200, 'not json']] as $ans) {
        reset_api(['productOrder' => $ans]);
        $p = params();
        $r = dcxv_CreateAccount($p);
        has('outcome unknown', $r);
        has('the order key is kept, retry Create', $r);
        eq(1, preg_match('/^whmcs-77-[0-9a-f]{8}$/', $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]));
    }
    // a GraphQL refusal (errors[]) is an answer: not "unknown"
    reset_api(['productOrder' => ['errors' => [['message' => 'API key scope: billing required']]]]);
    $r = dcxv_CreateAccount(params());
    has('billing required', $r);
    eq(false, strpos($r, 'outcome unknown') !== false);
});

t('H2: the holder check skips Terminated / Cancelled services', function () {
    $GLOBALS['DB'] = function ($table, $wheres, $col) {
        foreach ($wheres as $w) {
            if ($w[0] === 'whereNotIn' && $w[1] === 'h.domainstatus') {
                return in_array('Terminated', $w[2], true) && in_array('Cancelled', $w[2], true) ? null : 92;
            }
        }
        return 92;
    };
    reset_api(['productId' => function ($req) {
        return ['data' => ['productId' => ['id' => $req['variables']['id']]]];
    }]);
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = '6000';
    eq('success', dcxv_aRelink($p));
});

t('M2: the secret is read through WHMCS\Config\Setting when present, written by Capsule; a write error is in the message', function () {
    $f = tempnam(sys_get_temp_dir(), 'dcxv');
    file_put_contents($f, '<?php
namespace WHMCS\Config {
    class Setting
    {
        public static $reads = 0;
        public static function getValue($k) { self::$reads++; return isset(\WHMCS\Database\Capsule::$rows[$k]) ? \WHMCS\Database\Capsule::$rows[$k] : null; }
        public static function setValue($k, $v) { throw new \Exception("setValue must not be used"); }
    }
}
namespace WHMCS\Database {
    class Q
    {
        public $t;
        public $k;
        public function __construct($t) { $this->t = $t; }
        public function __call($m, $a) { if ($m === "where" && $a[0] === "setting") { $this->k = $a[1]; } return $this; }
        public function value($c) { if ($this->t === "tblconfiguration") { throw new \Exception("read not through Setting"); } return null; }
        public function exists() { return isset(Capsule::$rows[$this->k]); }
        public function insert($r) { if (Capsule::$fail) { throw new \Exception("db is read-only"); } Capsule::$rows[$r["setting"]] = $r["value"]; return true; }
    }
    class Capsule
    {
        public static $rows = [];
        public static $fail = false;
        public static function table($t) { return new Q($t); }
    }
}
namespace {
    define("DCXV_TEST", true);
    require ' . var_export(__DIR__ . '/../modules/servers/dcxv/lib/api.php', true) . ';
    $s = dcxv_link_secret();
    echo preg_match("/^[0-9a-f]{64}$/", $s) && WHMCS\Database\Capsule::$rows["DcxvLinkSecret"] === $s && dcxv_link_secret() === $s && WHMCS\Config\Setting::$reads > 1 ? "SAME" : "BAD";
    WHMCS\Database\Capsule::$rows = [];
    WHMCS\Database\Capsule::$fail = true;
    try { dcxv_link_secret(); } catch (DcxvError $e) { echo "|" . $e->getMessage(); }
}
');
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($f) . ' 2>&1');
    unlink($f);
    has('SAME|', $out);
    has('db is read-only', $out);
});

t('M2: two first uses at once end on the first stored secret, never overwritten', function () {
    $GLOBALS['CONFIG'] = [];
    $first = dcxv_link_secret();
    // the second use read before the first stored: its exists() finds the row, no insert
    $GLOBALS['STALE_READS'] = 1;
    eq($first, dcxv_link_secret());
    eq(0, $GLOBALS['STALE_READS']);
    // both checked before either inserted: the second insert hits the duplicate, which is fine
    $GLOBALS['STALE_READS'] = 1;
    $GLOBALS['STALE_EXISTS'] = 1;
    eq($first, dcxv_link_secret());
    eq(0, $GLOBALS['STALE_EXISTS']);
    eq($first, $GLOBALS['CONFIG'][DCXV_LINK_SETTING]);
    unset($GLOBALS['CONFIG'][DCXV_LINK_SETTING]);
});

t('L1: re-link stores the id without whitespace', function () {
    reset_api(['productId' => function ($req) {
        return ['data' => ['productId' => ['id' => $req['variables']['id']]]];
    }]);
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = " 60\t00 ";
    eq('success', dcxv_aRelink($p));
    eq('6000', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
    eq(6000, $GLOBALS['CALLS'][0]['vars']['id']);
    eq('success', dcxv_SuspendAccount($p));
});

t('L2: the link secret is checked before the balance gate and the order key', function () {
    $GLOBALS['CONFIG'][DCXV_LINK_SETTING] = 'short';
    $p = params();
    has('link secret', dcxv_CreateAccount($p));
    eq(['productOS', 'productCalcPrice'], ops());
    eq(false, isset($p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY]));
    unset($GLOBALS['CONFIG'][DCXV_LINK_SETTING]);
});

t('L3: an unlock DCXV refuses with err is not followed by a re-lock', function () {
    reset_api([
        'productId' => ['data' => ['productId' => ['id' => 5001, 'blocked' => true, 'blocked_reason' => 'client_lock']]],
        'productSet' => ['data' => ['productSet' => ['id' => 5001, 'err' => 'rate limit 30']]],
    ]);
    $r = dcxv_TerminateAccount(provisioned());
    eq(['productId', 'productSet'], ops());
    has('rate limit 30', $r);
});

t('L6: a Terminated service says terminated, not being set up', function () {
    eq('This service is terminated.', dcxv_ClientArea(params(['status' => 'Terminated']))['templateVariables']['error']);
    eq('Your server is being set up.', dcxv_ClientArea(params())['templateVariables']['error']);
});

// --- critic round 6

t('M1: Suspend / Unsuspend need DCXV to confirm the lock state', function () {
    foreach ([['blocked' => false, 'blocked_reason' => ''], ['blocked' => true, 'blocked_reason' => 'unpaid'], []] as $ans) {
        reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001] + $ans]]]);
        has('did not confirm the lock', dcxv_SuspendAccount(provisioned()));
    }
    foreach ([['blocked' => true, 'blocked_reason' => 'unpaid'], []] as $ans) {
        reset_api(['productSet' => ['data' => ['productSet' => ['id' => 5001] + $ans]]]);
        has('did not confirm the unlock', dcxv_UnsuspendAccount(provisioned()));
    }
});

t('M2: an order unpaid in the answer but paid on the re-read is kept, not removed', function () {
    reset_api([
        'productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => null]]],
        'productId' => ['data' => ['productId' => ['id' => 5002, 'next_pay' => '2027-01-05', 'ip' => '1.2.3.9']]],
    ]);
    $p = params();
    eq('success', dcxv_CreateAccount($p));
    eq(false, in_array('productRem', ops(), true));
    eq('5002', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
    eq(dcxv_link_sig($p, 5002), $p['model']->serviceProperties->data[DCXV_FIELD_LINK]);
    eq('1.2.3.9', $p['model']->serviceProperties->data['Dedicated IP']);
    // the re-read fails: not removed, id kept
    reset_api([
        'productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => null]]],
        'productId' => [504, ''],
    ]);
    $p = params();
    has('could not be removed', dcxv_CreateAccount($p));
    eq(false, in_array('productRem', ops(), true));
    eq('5002', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
});

t('M3: no answer to productRem = outcome unknown with the state read back', function () {
    $n = 0;
    reset_api([
        'productRem' => [504, 'gateway timeout'],
        'productId' => function () use (&$n) {
            return $n++ === 0 ? ['data' => ['productId' => ['id' => 5001, 'blocked' => false]]] : ['data' => ['productId' => null]];
        },
    ]);
    $r = dcxv_TerminateAccount(provisioned());
    eq(['productId', 'productRem', 'productId'], ops());
    has('Removal outcome unknown, check DCXV (DCXV API answered HTTP 504)', $r);
    has('unknown whether it was removed', $r);
    eq(false, strpos($r, 'Server not removed') !== false);
});

t('L1: clearing the order key empties it on every product', function () {
    $GLOBALS['DB'] = function ($table, $wheres, $col) {
        return $col === 'pluck:id' ? [13, 23] : null;
    };
    reset_api(['productOrder' => ['data' => ['productOrder' => ['id' => null, 'err' => 'rate limit']]]]);
    dcxv_CreateAccount(params());
    list($table, $wheres, $row) = end($GLOBALS['UPDATES']);
    eq('tblcustomfieldsvalues', $table);
    eq(true, in_array(['whereIn', 'fieldid', [13, 23]], $wheres, true));
    $GLOBALS['UPDATES'] = [];
    reset_api(['productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => null]]]]);
    dcxv_CreateAccount(params());
    list($table, $wheres, $row) = end($GLOBALS['UPDATES']);
    eq(['tblcustomfieldsvalues', ['value' => '']], [$table, $row]);
});

t('L3: a failure after the id is saved says already provisioned, mark Active', function () {
    // the admin-only update throws (a DB error) once the order is placed and the id saved
    $p = params();
    $GLOBALS['UPDATE_FAIL'] = function () {
        return in_array('productOrder', ops(), true);
    };
    $r = dcxv_CreateAccount($p);
    unset($GLOBALS['UPDATE_FAIL']);
    has('DCXV server 5001 is ordered and saved, already provisioned: mark the service Active', $r);
    eq('5001', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
});

t('pre-publish M1: paid on the re-read, then a save failure says mark Active, never unpaid / terminate', function () {
    reset_api([
        'productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => '0000-00-00']]],
        'productId' => ['data' => ['productId' => ['id' => 5002, 'next_pay' => '2027-01-05', 'ip' => '1.2.3.4']]],
    ]);
    $p = params();
    $GLOBALS['UPDATE_FAIL'] = function () {
        return in_array('productOrder', ops(), true);
    };
    $r = dcxv_CreateAccount($p);
    unset($GLOBALS['UPDATE_FAIL']);
    has('DCXV server 5002 is ordered and saved, already provisioned: mark the service Active', $r);
    eq(false, strpos($r, 'unpaid') !== false);
    eq(false, in_array('productRem', ops(), true));
});

t('pre-publish M1: a failed re-read removes nothing and keeps the id', function () {
    reset_api([
        'productOrder' => ['data' => ['productOrder' => ['id' => 5002, 'err' => null, 'next_pay' => '0000-00-00']]],
        'productId' => ['errors' => [['message' => 'boom']]],
    ]);
    $p = params();
    has('could not be removed', dcxv_CreateAccount($p));
    eq(false, in_array('productRem', ops(), true));
    eq('5002', $p['model']->serviceProperties->data[DCXV_FIELD_ID]);
});

t('pre-publish: Re-link makes the module fields admin-only', function () {
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ID] = '6000';
    reset_api(['productId' => ['data' => ['productId' => ['id' => 6000]]]]);
    $GLOBALS['UPDATES'] = [];
    eq('success', dcxv_aRelink($p));
    list($table, , $row) = end($GLOBALS['UPDATES']);
    eq(['tblcustomfields', ['adminonly' => 'on']], [$table, $row]);
});

t('pre-publish: a stored order key is escaped in admin errors', function () {
    $p = params();
    $p['model']->serviceProperties->data[DCXV_FIELD_ORDER_KEY] = '<img src=x>';
    own_fields($p['model']->serviceProperties);
    $r = dcxv_SuspendAccount($p);
    has('&lt;img src=x&gt;', $r);
    eq(false, strpos($r, '<img') !== false);
});

t('L4: the client area finds an id on another product', function () {
    $link = dcxv_link_sig(params(), 5001);
    field_rows(function () use ($link) {
        return [[5, DCXV_FIELD_ID, '5001', 1], [5, DCXV_FIELD_LINK, $link, 1]];
    });
    reset_api(['productMon' => ['data' => ['productMon' => ['id' => 5001, 'stat' => '{"status":"running"}']]]]);
    $r = dcxv_ClientArea(params(['pid' => 6]));
    eq('RUNNING', $r['templateVariables']['server']['power']);
});

// --- secrets: run last, over every log line written above

t('the API key and root password never reach the stored module log', function () {
    eq(true, count($GLOBALS['LOGS']) > 20);
    foreach ($GLOBALS['LOGS'] as $l) {
        if (!array_intersect(['hashkey', 'dcxv_ROTATED_key'], $l['replace'])) {
            eq(true, in_array(KEY, $l['replace'], true), 'key in replace list of ' . $l['action']);
        }
        eq(false, strpos($l['stored'], KEY) !== false, 'key stored by ' . $l['action']);
        eq(false, strpos($l['stored'], ROOT_PASS) !== false, 'password stored by ' . $l['action']);
    }
});

t('the API key never appears in an error string', function () {
    reset_api(['userMy' => [500, 'boom']]);
    eq(false, strpos(dcxv_TestConnection(params())['error'], KEY));
    reset_api(['productSet' => ['errors' => [['message' => 'x']]]]);
    eq(false, strpos(dcxv_SuspendAccount(provisioned()), KEY));
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);

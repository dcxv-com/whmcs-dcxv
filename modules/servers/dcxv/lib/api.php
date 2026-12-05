<?php
// DCXV GraphQL client for the WHMCS module: transport, auth, logging, input checks.
// The operations are the ones the `dcxv` CLI sends (cli/src/queries.js), trimmed to what the module reads.

if (!defined('WHMCS') && !defined('DCXV_TEST')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

const DCXV_MODULE = 'dcxv';
const DCXV_VERSION = '1.0.0';
const DCXV_DEFAULT_HOST = 'dcxv.com';
const DCXV_FIELD_ID = 'DCXV Server ID';
const DCXV_FIELD_ORDER_KEY = 'DCXV Order Key';
// HMAC of service id + server id written next to the id: an id the module did not save (hand edit, a client-editable field) is refused
const DCXV_FIELD_LINK = 'DCXV Link';
// tblconfiguration setting holding the HMAC key of DCXV Link: random, made once, so an API key rotation keeps every link
const DCXV_LINK_SETTING = 'DcxvLinkSecret';

// productSet answers null when DCXV refused it without a message (production masks resolver errors)
const DCXV_REFUSED = 'DCXV refused the request (server not found, suspended by DCXV, or the API key lacks the write scope)';

const DCXV_Q_ACCOUNT = 'query { userMy { id email rest curr sign } }';
const DCXV_Q_OS = 'query { productOS { id name } }';
const DCXV_Q_CAN_SPEND = 'query($amount: Float!) { userCanSpend(amount: $amount) }';
const DCXV_Q_CALC_PRICE = 'query($inp: inpProdOrder!) { productCalcPrice(inp: $inp) { price ok reason promo } }';
const DCXV_Q_PRODUCT = 'query($id: Int!) { productId(id: $id) { id vid type installed next_pay active blocked blocked_reason hostname os cores ram hdd ipcnt ip ips { ip mac ptr } login pass backup } }';
const DCXV_Q_MON = 'query($id: Int!) { productMon(id: $id) { id installed next_pay hostname login pass ip ips { ip mac ptr } blocked blocked_reason price stat progress cores hdd ram ipcnt } }';
const DCXV_M_ORDER = 'mutation($inp: inpProdOrder!) { productOrder(inp: $inp) { id err code ret type created installed next_pay active hostname os cores ram hdd ipcnt ip login pass price } }';
const DCXV_M_SET = 'mutation($inp: inpProdSet!) { productSet(inp: $inp) { id err ret progress hostname blocked blocked_reason next_pay price ips { ip mac ptr } os } }';
const DCXV_M_REM = 'mutation($id: Int!) { productRem(id: $id) }';

// the same rule api-my applies to a PTR (SDL/Product.js PTR_RE)
const DCXV_PTR_RE = '/^(?=.{1,253}$)([a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*(?![0-9]+$)[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/iD';

class DcxvError extends Exception
{
}

// DCXV answered with its own `err`: it refused, nothing changed
class DcxvErrAnswer extends DcxvError
{
}

// no usable answer (network, timeout, non-200, not JSON): the call may have run at DCXV
class DcxvNoAnswer extends DcxvError
{
}

// our own input checks: safe to show a customer as is
class DcxvInputError extends DcxvError
{
}

// Tests swap the HTTP layer here; a transport is fn(string $url, array $headers, string $body): [int $status, string $body]
function dcxv_transport($set = null)
{
    static $transport = null;
    if ($set !== null) {
        $transport = $set;
    }
    return $transport ?: 'dcxv_curl';
}

function dcxv_curl($url, array $headers, $body)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        // above nginx's 60 s proxy_read_timeout in front of api-my: a slower call ends as an HTTP 504, its outcome unknown
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'dcxv-whmcs/' . DCXV_VERSION,
    ]);
    $out = curl_exec($ch);
    if ($out === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new DcxvError('Network error contacting DCXV: ' . $err);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $out];
}

function dcxv_base(array $params)
{
    $host = strtolower(trim(isset($params['serverhostname']) ? (string) $params['serverhostname'] : ''));
    if ($host === '') {
        $host = DCXV_DEFAULT_HOST;
    }
    // a host only: no scheme, path or credentials can ride in from the server config
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:[0-9]{1,5})?$/D', $host)) {
        throw new DcxvError('Invalid DCXV hostname in the server config (expected e.g. dcxv.com)');
    }
    return 'https://' . $host;
}

function dcxv_key(array $params)
{
    $key = trim(isset($params['serverpassword']) ? (string) $params['serverpassword'] : '');
    if ($key === '') {
        $key = trim(isset($params['serveraccesshash']) ? (string) $params['serveraccesshash'] : '');
    }
    if ($key === '') {
        throw new DcxvError('No DCXV API key: put it in the server Password (or Access Hash) field');
    }
    return $key;
}

// the values of secret fields in an answer (root password, console capability), masked in the module log
function dcxv_find_secrets($data, array $fields, array &$out, $depth = 0)
{
    if (!is_array($data) || $depth > 6) {
        return;
    }
    foreach ($data as $k => $v) {
        if (is_string($k) && in_array($k, $fields, true) && is_string($v) && $v !== '') {
            $out[] = $v;
        } elseif (is_array($v)) {
            dcxv_find_secrets($v, $fields, $out, $depth + 1);
        }
    }
}

function dcxv_log($action, $request, $response, $processed, array $secrets)
{
    if (!function_exists('logModuleCall')) {
        return;
    }
    // a secret with " \ / or non-ASCII is escaped inside JSON text: mask those forms too
    $all = [];
    foreach (array_filter($secrets, 'strlen') as $s) {
        $all[] = $s;
        $all[] = substr(json_encode($s), 1, -1);
        $all[] = substr(json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);
    }
    logModuleCall(DCXV_MODULE, $action, $request, $response, $processed, array_values(array_unique(array_filter($all, 'strlen'))));
}

// One GraphQL call. Returns `data`; throws DcxvError with a message fit for the WHMCS admin.
function dcxv_gql(array $params, $action, $query, array $vars = [], array $secretFields = ['pass'])
{
    $key = dcxv_key($params);
    $url = dcxv_base($params) . '/api/graphql';
    $body = json_encode($vars ? ['query' => $query, 'variables' => $vars] : ['query' => $query]);
    $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $key];
    $secrets = [$key];
    try {
        list($status, $raw) = call_user_func(dcxv_transport(), $url, $headers, $body);
    } catch (DcxvError $e) {
        dcxv_log($action, $body, $e->getMessage(), null, $secrets);
        throw new DcxvNoAnswer($e->getMessage());
    }
    $json = json_decode((string) $raw, true);
    if (is_array($json) && isset($json['data'])) {
        dcxv_find_secrets($json['data'], $secretFields, $secrets);
    }
    // processed null: the raw answer is logged already, a decoded copy is one more place a secret could show
    dcxv_log($action, $body, $raw, null, $secrets);

    if ($status !== 200) {
        throw new DcxvNoAnswer('DCXV API answered HTTP ' . $status);
    }
    if ($raw === '' || $raw === null) {
        throw new DcxvNoAnswer('Empty answer from the DCXV API (malformed request)');
    }
    if (!is_array($json)) {
        throw new DcxvNoAnswer('Invalid (non-JSON) answer from the DCXV API');
    }
    if (!empty($json['errors'])) {
        $msgs = [];
        foreach ($json['errors'] as $e) {
            $msgs[] = isset($e['message']) ? (string) $e['message'] : 'unknown error';
        }
        throw new DcxvError('DCXV API error: ' . implode('; ', $msgs));
    }
    return isset($json['data']) && is_array($json['data']) ? $json['data'] : [];
}

// A product payload: null = refused, `err` = DCXV's own reason
function dcxv_payload(array $data, $field)
{
    $p = isset($data[$field]) ? $data[$field] : null;
    if (!is_array($p)) {
        throw new DcxvError(DCXV_REFUSED);
    }
    if (!empty($p['err'])) {
        throw new DcxvErrAnswer('DCXV: ' . $p['err']);
    }
    return $p;
}

function dcxv_set(array $params, $action, array $inp, array $secretFields = ['pass'])
{
    $inp['id'] = dcxv_server_id($params);
    return dcxv_payload(dcxv_gql($params, $action, DCXV_M_SET, ['inp' => $inp], $secretFields), 'productSet');
}

function dcxv_product(array $params, $id = null)
{
    $data = dcxv_gql($params, 'productId', DCXV_Q_PRODUCT, ['id' => $id === null ? dcxv_server_id($params) : (int) $id]);
    return dcxv_payload($data, 'productId');
}

// The orderable OS images, without the end-of-life ones (the CLI's `dcxv os` filter)
function dcxv_os_list(array $params)
{
    $data = dcxv_gql($params, 'productOS', DCXV_Q_OS);
    $out = [];
    foreach (isset($data['productOS']) && is_array($data['productOS']) ? $data['productOS'] : [] as $o) {
        if (isset($o['id'], $o['name']) && !preg_match('/EOL/i', $o['name'])) {
            $out[(int) $o['id']] = (string) $o['name'];
        }
    }
    return $out;
}

// a model attribute; WHMCS models are Eloquent, where isset() on an attribute can be false, so read it
function dcxv_model_attr(array $params, $name)
{
    return isset($params['model']) && is_object($params['model']) ? $params['model']->$name : null;
}

// a module param, else the same value from the service model (status / dedicatedip are not documented params)
function dcxv_param(array $params, $key, $attr)
{
    return isset($params[$key]) ? (string) $params[$key] : (string) dcxv_model_attr($params, $attr);
}

function dcxv_props(array $params)
{
    $sp = dcxv_model_attr($params, 'serviceProperties');
    return is_object($sp) ? $sp : null;
}

function dcxv_prop_get(array $params, $name)
{
    $sp = dcxv_props($params);
    if ($sp) {
        return trim((string) $sp->get($name));
    }
    return isset($params['customfields'][$name]) ? trim((string) $params['customfields'][$name]) : '';
}

function dcxv_prop_save(array $params, array $values)
{
    $sp = dcxv_props($params);
    if (!$sp) {
        throw new DcxvError('WHMCS 7.2+ is required (service properties)');
    }
    $sp->save($values);
}

// read through WHMCS's own settings API when present, else Capsule (tests)
function dcxv_setting_get()
{
    if (class_exists('WHMCS\\Config\\Setting')) {
        return trim((string) \WHMCS\Config\Setting::getValue(DCXV_LINK_SETTING));
    }
    return trim((string) Capsule::table('tblconfiguration')->where('setting', DCXV_LINK_SETTING)->value('value'));
}

function dcxv_link_secret()
{
    $secret = dcxv_setting_get();
    $why = '';
    if ($secret === '') {
        // a new secret would orphan every stored link: a lost setting needs a hand restore
        if (dcxv_field_values(DCXV_FIELD_LINK)->where('v.value', '!=', '')->value('v.relid')) {
            throw new DcxvError(DCXV_LINK_SETTING . ' is missing from tblconfiguration while DCXV links exist: restore it (or set any 64-hex value, then Re-link each service)');
        }
        // insert if absent, never overwrite: two first uses must end on one stored secret
        try {
            if (!Capsule::table('tblconfiguration')->where('setting', DCXV_LINK_SETTING)->exists()) {
                Capsule::table('tblconfiguration')->insert(['setting' => DCXV_LINK_SETTING, 'value' => bin2hex(random_bytes(32))]);
            }
        } catch (Throwable $e) {
            // a duplicate from a concurrent first use is fine: the re-read takes the stored one
            $why = ': ' . $e->getMessage();
        }
        $secret = dcxv_setting_get();
    }
    if (strlen($secret) < 32) {
        throw new DcxvError('Could not read or store the DCXV link secret (' . DCXV_LINK_SETTING . ' in tblconfiguration)' . $why);
    }
    return $secret;
}

function dcxv_link_sig(array $params, $id)
{
    return hash_hmac('sha256', 'dcxv-link|' . (int) $params['serviceid'] . '|' . (int) $id, dcxv_link_secret());
}

// the values of one module custom field across services (fieldname exact or "name|label")
function dcxv_field_values($name)
{
    return Capsule::table('tblcustomfieldsvalues as v')
        ->join('tblcustomfields as f', 'f.id', '=', 'v.fieldid')
        ->where('f.type', 'product')
        ->where(function ($q) use ($name) {
            $q->where('f.fieldname', $name)->orWhere('f.fieldname', 'like', $name . '|%');
        });
}

// this service's field as stored now, past the serviceProperties cache: the newest non-empty value on any product,
// so a product change (WHMCS carrying the values over or not) still finds the id / order key
function dcxv_field_db(array $params, $name)
{
    return trim((string) dcxv_field_values($name)->where('v.relid', (int) $params['serviceid'])->whereRaw("TRIM(v.value) <> ''")
        ->orderBy('v.updated_at', 'desc')->orderBy('v.id', 'desc')->value('v.value'));
}

// this service's field, current product first, else the newest non-empty value on another product
function dcxv_field_any(array $params, $name)
{
    $v = dcxv_prop_get($params, $name);
    return $v !== '' ? $v : dcxv_field_db($params, $name);
}

// a where-closure matching any of these field names, exact or "name|label" (like the reads)
function dcxv_fieldnames(array $names)
{
    return function ($q) use ($names) {
        foreach ($names as $n) {
            $q->orWhere('fieldname', $n)->orWhere('fieldname', 'like', $n . '|%');
        }
    };
}

// empties these module fields of this service on every product (a value left on an old product would read as current)
function dcxv_field_clear_all(array $params, array $names = [DCXV_FIELD_ID, DCXV_FIELD_LINK, DCXV_FIELD_ORDER_KEY])
{
    $ids = Capsule::table('tblcustomfields')->where('type', 'product')->where(dcxv_fieldnames($names))->pluck('id');
    $ids = is_array($ids) ? $ids : $ids->all();
    if ($ids) {
        Capsule::table('tblcustomfieldsvalues')->where('relid', (int) $params['serviceid'])->whereIn('fieldid', $ids)->update(['value' => '']);
    }
}

// the other live WHMCS service whose "DCXV Server ID" holds this id (whitespace ignored), else 0
function dcxv_id_holder(array $params, $id)
{
    return (int) dcxv_field_values(DCXV_FIELD_ID)
        ->join('tblhosting as h', 'h.id', '=', 'v.relid')
        ->whereNotIn('h.domainstatus', ['Terminated', 'Cancelled'])
        ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(v.value, ' ', ''), '\\t', ''), '\\n', ''), '\\r', '') = ?", [(string) (int) $id])
        ->where('v.relid', '!=', (int) $params['serviceid'])
        ->value('v.relid');
}

// the server's state after an unclear removal, in words: removed (DCXV says no server), unknown (no answer, or
// productId null: production masks any error to null), still locked (reason), or RUNNING (present, not blocked)
function dcxv_gone(array $params, $id)
{
    try {
        $d = dcxv_gql($params, 'productId', DCXV_Q_PRODUCT, ['id' => (int) $id]);
    } catch (DcxvError $e) {
        return stripos($e->getMessage(), 'no server') !== false ? 'server already removed (DCXV no longer shows it), check in DCXV' : 'unknown whether it was removed, check DCXV';
    }
    $p = isset($d['productId']) ? $d['productId'] : null;
    if (!is_array($p)) {
        return 'unknown whether it was removed, check DCXV';
    }
    return !empty($p['blocked']) ? 'the server still exists, still locked (' . (isset($p['blocked_reason']) ? $p['blocked_reason'] : '') . ')' : 'the server still exists and is RUNNING';
}

// customers must never see or edit the module's fields
function dcxv_admin_only(array $params)
{
    Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', (int) $params['pid'])
        ->where(dcxv_fieldnames([DCXV_FIELD_ID, DCXV_FIELD_LINK, DCXV_FIELD_ORDER_KEY]))->update(['adminonly' => 'on']);
}

// a DCXV Date (unix seconds or ms, or a date string) as Y-m-d; junk as is
function dcxv_date($v)
{
    $s = trim((string) $v);
    if (preg_match('/^[0-9]{9,13}$/D', $s)) {
        return gmdate('Y-m-d', strlen($s) > 11 ? intdiv((int) $s, 1000) : (int) $s);
    }
    return preg_match('/^\d{4}-\d{2}-\d{2}/', $s) ? substr($s, 0, 10) : $s;
}

// a stored order key without an id: an order may exist at DCXV (an answer lost before the id was saved)
function dcxv_pending_order(array $params)
{
    $key = dcxv_field_any($params, DCXV_FIELD_ORDER_KEY);
    return $key === '' ? '' : 'an order may exist under key ' . htmlspecialchars($key) . ': run Create again to recover it, or check DCXV';
}

function dcxv_server_id(array $params)
{
    $id = dcxv_field_any($params, DCXV_FIELD_ID);
    if ($id === '' && ($pending = dcxv_pending_order($params)) !== '') {
        throw new DcxvError('This service has no DCXV server id; ' . $pending);
    }
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) {
        throw new DcxvError('This service has no DCXV server yet (field "' . DCXV_FIELD_ID . '" is empty)');
    }
    if (!hash_equals(dcxv_link_sig($params, $id), dcxv_field_any($params, DCXV_FIELD_LINK))) {
        throw new DcxvError('DCXV server id ' . $id . ' was not set by this module: check it, then use "Re-link DCXV server"');
    }
    return (int) $id;
}

// a whole number within [min, max] from a string or int, else null
function dcxv_int($v, $min, $max)
{
    $s = trim((string) $v);
    if (!preg_match('/^[0-9]{1,9}$/D', $s)) {
        return null;
    }
    $n = (int) $s;
    return $n >= $min && $n <= $max ? $n : null;
}

function dcxv_valid_ptr($ptr)
{
    $ptr = rtrim(trim((string) $ptr), '.');
    return $ptr !== '' && preg_match(DCXV_PTR_RE, $ptr) ? strtolower($ptr) : null;
}

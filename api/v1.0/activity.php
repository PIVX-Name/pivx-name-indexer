<?php declare(strict_types=1);

use Indexer\Database;
use Indexer\Protocol;

/**
 * The changes of the names, newest first - what an explorer lists:
 *
 *   /v1.0/activity                          every change
 *   /v1.0/activity/name/{name}              the changes of a name
 *   /v1.0/activity/owner/{pubkey}           the changes that left a name with this key, and those
 *                                           that took one from it
 *   /v1.0/activity/address/{address}        the changes that pointed a name at this address, and
 *                                           those that pointed one away from it
 *   /v1.0/activity/block/{height or hash}   the changes carried out in a block
 *   /v1.0/activity/tx/{txid}                the change a transaction carried out (one at most: a
 *                                           transaction carries one command)
 *
 * Each row is a `domains_history` row - the state a change left the name in - together with the
 * owner, the address and the price of the change before it of the same name, `prev_owner_pubkey`,
 * `prev_target_address` and `prev_price` (null for the first one, a REG): what the change took the
 * name from. A CHG or a BUY moves a name from one owner to another, and is listed for both. A BUY's
 * own price is 0, as the name is no longer for sale after it: the price paid is its `prev_price`. `domain_block_hash` is
 * null in a row the sync has not filled the hash of in yet (a node set up before 1.6.0, see
 * fillBlockHashes()).
 *
 * The order is that of the chain, newest first: by block, then by nonce (the rows of a name in one
 * block are in nonce order, as its nonces strictly increase), then by name. That makes every row's
 * place unique, so a page can end anywhere. POST, every field optional:
 * - `count`: at most API_MAX_COUNT rows, 50 if left out;
 * - `op`: a list of operations, the rows of only those;
 * - `from_block_id`, `from_nonce` and `from_name`: the last row of a page, to read the rows after
 *   it. `from_block_id` alone starts at the block below it, as history does.
 *
 * @var array $uri
 * @var int $reqCnt
 * @var Database $db
 */

$map = [];
$where = [];
$mode = $uri[2] ?? '';
$value = $uri[3] ?? '';
if ($mode === '' ? $reqCnt !== 2 : $reqCnt !== 4) {
    throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
}
switch ($mode) {
    case '':
        break;
    case 'name':
        // As history takes it: lowercased, the one spelling a name has.
        if (!Protocol::isDomainNameValid($value = strtolower($value))) {
            throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
        }
        $where[] = '`h`.`domain_name` = {:value:}';
        break;
    case 'owner':
    case 'address':
        // Neither is lowercased: both validators take only the canonical lowercase spelling, as
        // resolve's owner and reverse lookups do.
        $column = $mode === 'owner' ? 'owner_pubkey' : 'target_address';
        if ($mode === 'owner' ? !Protocol::isValidEd25519Pubkey($value) : !Protocol::isAddressValid($value)) {
            throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
        }
        // The names it ever had, by its key, and of their rows those with it, and those right after
        // one with it: where the name went from it. Only the rows of those names are read.
        $where[] = '`h`.`domain_name` IN (SELECT `domain_name` FROM `domains_history` WHERE `' . $column . '` = {:value:})';
        $where[] = '(`h`.`' . $column . '` = {:value:} OR `p`.`' . $column . '` = {:value:})';
        break;
    case 'block':
        // A height (int unsigned: ten digits at most), or a block's hash.
        if (ctype_digit($value) && strlen(ltrim($value, '0')) <= 10 && (int)$value <= 0xFFFFFFFF) {
            $value = (int)$value;
            $where[] = '`h`.`domain_block_id` = {:value:}';
        } elseif (preg_match('/^[0-9a-f]{64}$/D', $value) === 1) {
            $where[] = '`h`.`domain_block_hash` = {:value:}';
        } else {
            throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
        }
        break;
    case 'tx':
        if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
            throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
        }
        $where[] = '`h`.`domain_tx` = {:value:}';
        break;
    default:
        throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
}
$map['{:value:}'] = $value;

$count = 50;
$ops = null;
$fromBlock = 0;
$fromNonce = null;
$fromName = null;
if (($raw = file_get_contents('php://input')) !== '') {
    $input = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
    // The fields come in a JSON object, as history's do.
    if (!is_array($input)) {
        throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
    }
    $count = getParamCount($input['count'] ?? 0, $count, API_MAX_COUNT);
    if (array_key_exists('op', $input)) {
        $ops = $input['op'];
        // Strings checked first: array_diff() reads every element as a string, an array among
        // them with a warning.
        if (!is_array($ops) || $ops === [] || !array_is_list($ops) ||
            count(array_filter($ops, is_string(...))) !== count($ops) || array_diff($ops, Protocol::getOps()) !== []) {
            throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
        }
    }
    $fromBlock = getParamBlock($input['from_block_id'] ?? 0);
    // The rest of the cursor: both or neither, and only with its block.
    if (array_key_exists('from_nonce', $input) || array_key_exists('from_name', $input)) {
        $fromNonce = $input['from_nonce'] ?? null;
        $fromName = $input['from_name'] ?? null;
        if ($fromBlock === 0 || !is_int($fromNonce) || $fromNonce < 0 ||
            !is_string($fromName) || !Protocol::isDomainNameValid($fromName)) {
            throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
        }
    }
}

if ($ops !== null) {
    $where[] = '`h`.`op` IN {:ops:}';
    $map['{:ops:}'] = array_values(array_unique($ops));
}
if ($fromBlock !== 0) {
    $map['{:from_block:}'] = $fromBlock;
    if ($fromName === null) {
        $where[] = '`h`.`domain_block_id` < {:from_block:}';
    } else {
        // The rows after (block, nonce, name) in the answer's order, written out rather than as a
        // row comparison, so that MySQL reads them as ranges of `block_nonce` (which holds
        // `domain_name` after its own columns, as every InnoDB key holds the primary key).
        $where[] = '(`h`.`domain_block_id` < {:from_block:} OR (`h`.`domain_block_id` = {:from_block:} AND ' .
            '(`h`.`nonce` < {:from_nonce:} OR (`h`.`nonce` = {:from_nonce:} AND `h`.`domain_name` < {:from_name:}))))';
        $map['{:from_nonce:}'] = $fromNonce;
        $map['{:from_name:}'] = $fromName;
    }
}

// The change before each row, of the same name: the row right below it in the primary key's order.
// Read for the rows of the page only, by the primary key.
$qr = $db->doPlainQuery(
    'SELECT `h`.`domain_name`, `h`.`domain_block_id`, `h`.`domain_block_hash`, `h`.`domain_ts`, `h`.`domain_tx`,
            `h`.`op`, `h`.`owner_pubkey`, `h`.`target_address`, `h`.`price`, `h`.`nonce`,
            `p`.`owner_pubkey` AS `prev_owner_pubkey`, `p`.`target_address` AS `prev_target_address`,
            `p`.`price` AS `prev_price`
       FROM `domains_history` AS `h`
       LEFT JOIN LATERAL (
            SELECT `q`.`owner_pubkey`, `q`.`target_address`, `q`.`price` FROM `domains_history` AS `q`
             WHERE `q`.`domain_name` = `h`.`domain_name` AND (`q`.`domain_block_id` < `h`.`domain_block_id` OR
                   (`q`.`domain_block_id` = `h`.`domain_block_id` AND `q`.`nonce` < `h`.`nonce`))
             ORDER BY `q`.`domain_block_id` DESC, `q`.`nonce` DESC LIMIT 1
       ) AS `p` ON TRUE' .
    ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') .
    ' ORDER BY `h`.`domain_block_id` DESC, `h`.`nonce` DESC, `h`.`domain_name` DESC LIMIT ' . $count,
    $map
);
if ($qr === false) {
    throw new RuntimeException(API_ERROR_INTERNAL, INT_EXC_DB);
}

$out = [];
while ($r = $qr->fetch_assoc()) {
    if ($r['domain_block_hash'] === '') {
        $r['domain_block_hash'] = null;
    }
    $out[] = $r;
}

apiAnswer('response', $out);

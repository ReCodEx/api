<?php
/** Adminer - Compact database management
* @link https://www.adminer.org/
* @author Jakub Vrana, https://www.vrana.cz/
* @copyright 2007 Jakub Vrana
* @license https://www.apache.org/licenses/LICENSE-2.0 Apache License, Version 2.0
* @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License, version 2 (one or other)
* @version 6.3.4
*/
// this is matched by compile.php

namespace Adminer;

if (isset($_GET["status"])) {
	$_GET["variables"] = $_GET["status"];
}
if (isset($_GET["import"])) {
	$_GET["sql"] = $_GET["import"];
}
?>
<?php
// this is matched by compile.php
 // must be first, the coverage doesn't cover the files compiled before it starts
?>
<?php
const VERSION = "6.3.4";

?>
<?php
error_reporting(24575); // all but E_DEPRECATED (overriding mysqli methods without types is deprecated)
set_error_handler(function ($errno, $errstr) {
	// "Undefined array key" mutes $_GET["q"] if there's no ?q=
	// "Undefined offset" and "Undefined index" are older messages for the same thing
	return !!preg_match('~^Undefined (array key|offset|index)~', $errstr);
}, E_WARNING | E_NOTICE); // warning since PHP 8.0


// disable filter.default
if (!preg_match('~^(unsafe_raw)?$~', ini_get("filter.default")) || ini_get("filter.default_flags")) {
	foreach (array('_GET', '_POST', '_COOKIE', '_SERVER') as $val) {
		$unsafe = filter_input_array(constant("INPUT$val"), FILTER_UNSAFE_RAW);
		if ($unsafe) {
			$$val = $unsafe;
		}
	}
}

// Adminer sends only string cookies, an array would break the code reading them and the user couldn't get rid of it from inside Adminer
$_COOKIE = array_filter($_COOKIE, 'is_scalar');

if (function_exists("mb_internal_encoding")) {
	mb_internal_encoding("8bit");
}

?>
<?php
// This file is used both in Adminer and Adminer Editor.

/** Get database connection
* @param ?Db $connection2 custom connection to use instead of the default
* @return Db
*/
function connection(?Db $connection2 = null) {
	// can be used in customization, Db::$instance is minified
	return ($connection2 ?: Db::$instance);
}

/** Get Adminer object
* @return Adminer|Plugins
*/
function adminer() {
	return Adminer::$instance;
}

/** Get Driver object */
function driver(): Driver {
	return Driver::$instance;
}

/** Connect to the database */
function connect(): ?Db {
	$credentials = adminer()->credentials();
	$return = Driver::connect($credentials[0], $credentials[1], $credentials[2]);
	return (is_object($return) ? $return : null);
}

/** Unescape database identifier
* @param string $idf text inside ``
*/
function idf_unescape(string $idf): string {
	if (!preg_match('~^[`\'"[]~', $idf)) {
		return $idf;
	}
	$last = substr($idf, -1);
	return str_replace($last . $last, $last, substr($idf, 1, -1));
}

/** Shortcut for connection()->quote($string) */
function q(string $string): string {
	return connection()->quote($string);
}

/** Get a possibly missing item from a possibly missing array
* idx($row, $key) is better than $row[$key] ?? null because PHP will report error for undefined $row
* @param ?mixed[] $array
* @param array-key $key
* @param mixed $default
* @return mixed
*/
function idx(?array $array, $key, $default = null) {
	return ($array && array_key_exists($key, $array) ? $array[$key] : $default);
}

/** Remove non-digits from a string; used instead of intval() to not corrupt big numbers
* @return numeric-string
*/
function number(string $val): string {
	return preg_replace('~[^0-9]+~', '', $val);
}

/** Get regular expression to match integer types */
function int_type(): string {
	// int2, int4, int8 are returned by pg_field_type()
	return '(tiny|small|medium|big)?int(eger|\d)?';
}

/** Get regular expression to match numeric types */
function number_type(): string {
	// the type names are listed instead of matching substrings so that e.g. int4range, interval and point are not treated as numbers
	// the outer parentheses are the delimiters if the expression is passed to preg_match() alone; the expression is used also by JavaScript
	return '(^(' . int_type() . '|decimal|numeric|number|real|(binary_|half_|scaled_)?float\d?|(binary_)?double( precision)?|(small)?money)$)';
}

/** Get regular expression to match text types */
function text_type(): string {
	// enum and set exist only in MySQL, elsewhere they can be the name of a user type
	return 'char|text' . (JUSH == "sql" ? '|enum|set' : '');
}

/** Get regular expression to match MySQL geometry types */
function geometry_type(): string {
	// anchored to not match a foreign key to e.g. table points; MySQL 8 reports geometrycollection as geomcollection
	return '^(geom|(multi)?(point|linestring|polygon))[a-z]*$';
}

/** Check whether the type is a user type, e.g. an enum in PostgreSQL */
function is_user_type(string $type): bool {
	return in_array($type, idx(driver()->structuredTypes(), lang(0), array()));
}

/** Get full type for SQL with a quoted user type
* @param Field $field
*/
function full_type_sql(array $field): string {
	$type = $field["type"];
	return (is_user_type($type) ? idf_escape($type) . substr($field["full_type"], strlen($type)) : $field["full_type"]);
}

/** Check whether it makes sense to search the field for the value when searching in all columns
* @param Field $field
* @param array{op: string, val: string} $val
*/
function is_searchable(array $field, array $val): bool {
	if (!isset($field["privileges"]["where"])) {
		return false;
	}
	if (preg_match('~NULL$~', $val["op"])) {
		return true; // the value is not used
	}
	$type = $field["type"];
	$search = $val["val"];
	// MySQL blobs are not listed, they are displayed as text; vector is anchored to not match the PostgreSQL tsvector
	// binary is anchored to not match the Oracle binary_float and binary_double
	$binary = 'binary$|bytea|raw|image|bfile|^vector$'
		. (JUSH == "mssql" ? '|^timestamp$' : '|^bit') // MS SQL timestamp is a row version, its bit is a boolean displayed as 0 and 1
		. (JUSH == "oracle" ? '|^blob|^long|rowid' : '') // Oracle can compare none of its binary LOBs with a string
	;
	if (preg_match("~$binary~", $type)) {
		return false; // the value is displayed encoded or it can't be compared with a string at all
	}
	if (JUSH == "pgsql" && !preg_match('~' . text_type() . '~', $type)) {
		$null = "CAST(NULL AS $type)";
		if (driver()->convertSearch($null, $val, $field) == $null) { // a column converted to text can be compared with anything
			if ($val["op"] == "SQL") {
				return false; // don't try the condition, it could have side effects
			}
			static $searchable = array();
			$query = "SELECT " . adminer()->selectSearchCondition($null, $val["op"] ?: "IN", $search); // Editor sends no operator for IN
			if (!isset($searchable[$query])) {
				$searchable[$query] = !!connection()->query($query); // comparing with an invalid value fails even for NULL
			}
			return $searchable[$query];
		}
	}
	if (preg_match(number_type(), $type)) {
		$number = '-?\d+(\.\d+)?';
		$more = '';
		if (preg_match('~IN$~', $val["op"])) {
			$search = preg_replace('~^\s*\(\s*(.*?)\s*\)\s*$~s', '\1', $search); // the parentheses are optional
			$more = "( *, *$number)*";
		} elseif ($val["op"] == "BETWEEN") {
			$more = "\\s+AND\\s+$number";
		}
		return preg_match('~^' . $number . $more . '$~i', $search);
	}
	if (preg_match('~^(small)?date|^timestamp~', $type)) {
		return preg_match('~^\d+-\d+-\d+~', $search);
	}
	if (preg_match('~^time~', $type)) {
		return preg_match('~^\d+:\d+~', $search);
	}
	if (preg_match('~^bool~', $type) || (JUSH == "mssql" && $type == "bit")) { // MS SQL has no boolean type, bit holds 0 and 1
		return preg_match('~^(t|f|true|false|[01])$~i', $search);
	}
	return true; // unknown types are searched, the driver converts them to text
}

/** Escape or unescape string to use inside form [] */
function bracket_escape(string $idf, bool $back = false): string {
	// escape brackets inside name="x[]"; = would be treated as the end of the parameter name
	static $trans = array(':' => ':1', ']' => ':2', '[' => ':3', '"' => ':4', '=' => ':5');
	return strtr($idf, ($back ? array_flip($trans) : $trans));
}

/** Escape string to use in a query string */
function url_escape(?string $string): string {
	// unlike urlencode(), escapes only the characters misinterpreted by PHP or by the URL syntax and those rewritten by the browser
	/** @var string[] */ static $trans = array();
	if (!$trans) {
		$trans = array(' ' => '+');
		// "'<> are rewritten by the browser, #%&+=? are significant in the URL or in PHP
		foreach (str_split("\"'<>#%&+=?" . ini_get("arg_separator.input")) as $char) {
			$trans[$char] = sprintf('%%%02X', ord($char));
		}
		for ($i = 0; $i < 256; $i++) {
			if ($i < 32 || $i > 126) { // control characters are removed by the browser, the rest is not ASCII
				$trans[chr($i)] = sprintf('%%%02X', $i);
			}
		}
	}
	return strtr((string) $string, $trans);
}

/** Check if connection has at least the given version
* @param string|float $version required version
* @param string|float $maria_db required MariaDB version
*/
function min_version($version, $maria_db = "", ?Db $connection2 = null): bool {
	$connection2 = connection($connection2);
	$server_info = $connection2->server_info;
	if ($maria_db && preg_match('~([\d.]+)-MariaDB~', $server_info, $match)) {
		$server_info = $match[1];
		$version = $maria_db;
	}
	return $version && version_compare($server_info, $version) >= 0;
}

/** Get connection charset */
function charset(Db $connection): string {
	return (min_version("5.5.3", 0, $connection) ? "utf8mb4" : "utf8"); // SHOW CHARSET would require an extra query
}

/** Set PHP ini value if ini_set() is not disabled
* @param string|int|float|bool|null $value
* @return string|false false on failure
*/
function ini_set(string $option, $value) {
	return (function_exists('ini_set') ? \ini_set($option, $value) : false);
}

/** Get INI boolean value */
function ini_bool(string $ini): bool {
	$val = ini_get($ini);
	return (preg_match('~^(on|true|yes)$~i', $val) || (int) $val); // boolean values set by php_value are strings
}

/** Get INI bytes value */
function ini_bytes(string $ini): int {
	$val = ini_get($ini);
	switch (strtolower(substr($val, -1))) {
		case 'g':
			$val = (int) $val * 1024; // no break
		case 'm':
			$val = (int) $val * 1024; // no break
		case 'k':
			$val = (int) $val * 1024;
	}
	return $val;
}

/** Get the maximum number of rows that a form can send
* @param int $row number of inputs in one row
* @param int $other number of the other inputs
* @return int 0 if the number of fields is not limited
*/
function max_input_vars(int $row, int $other): int {
	$max = (int) ini_get("max_input_vars");
	return ($max ? (int) floor(($max - $other) / $row) : 0);
}

/** Get an error message about exceeding max_input_vars */
function max_input_vars_error(): string {
	$ini = "max_input_vars";
	return lang(1, "<b>$ini = " . ini_get($ini) . "</b>");
}

/** Check if SID is necessary */
function sid(): bool {
	static $return;
	if ($return === null) { // restart_session() defines SID
		$return = (SID && !($_COOKIE && ini_bool("session.use_cookies"))); // $_COOKIE - don't pass SID with permanent login
	}
	return $return;
}

/** Set password to session */
function set_password(string $vendor, ?string $server, string $username, ?string $password): void {
	if (is_string($password) && !$_COOKIE["adminer_key"]) { // the login form wasn't displayed in this browser session (permanent login, external login form)
		$params = session_get_cookie_params();
		$_COOKIE["adminer_key"] = rand_string();
		cookie("adminer_key", $_COOKIE["adminer_key"], $params["lifetime"]);
	}
	$_SESSION["pwds"][$vendor][$server][$username] = (is_string($password) ? array(encrypt_string($password, $_COOKIE["adminer_key"])) : $password);
}

/** Get password from session
* @return string|false|null null for missing password, false for expired password
*/
function get_password() {
	$return = get_session("pwds");
	if (is_array($return)) {
		$return = ($_COOKIE["adminer_key"]
			? decrypt_string($return[0], $_COOKIE["adminer_key"])
			: false
		);
	}
	return $return;
}

/** Get single value from database
* @return string|false|null false if error, null if the value is NULL
*/
function get_val(string $query, int $field = 0, ?Db $conn = null) {
	$conn = connection($conn);
	$result = $conn->query($query);
	if (!is_object($result)) {
		return false;
	}
	$row = $result->fetch_row();
	return ($row ? $row[$field] : false);
}

/** Get list of values from database
* @param array-key $column
* @return list<string>
*/
function get_vals(string $query, $column = 0): array {
	$return = array();
	$result = connection()->query($query);
	if (is_object($result)) {
		while ($row = $result->fetch_row()) {
			$return[] = $row[$column];
		}
	}
	return $return;
}

/** Get keys from first column and values from second
* @return string[]
*/
function get_key_vals(string $query, ?Db $connection2 = null, bool $set_keys = true): array {
	$connection2 = connection($connection2);
	$return = array();
	$result = $connection2->query($query);
	if (is_object($result)) {
		while ($row = $result->fetch_row()) {
			if ($set_keys) {
				$return[$row[0]] = $row[1];
			} else {
				$return[] = $row[0];
			}
		}
	}
	return $return;
}

/** Get all rows of result
* @return list<string[]> of associative arrays
*/
function get_rows(string $query, ?Db $connection2 = null, string $error = "<p class='error'>"): array {
	$conn = connection($connection2);
	$return = array();
	$result = $conn->query($query);
	if (is_object($result)) { // can return true
		while ($row = $result->fetch_assoc()) {
			$return[] = $row;
		}
	} elseif (!$result && !$connection2 && $error && (defined('Adminer\PAGE_HEADER') || $error == "-- ")) {
		echo $error . adminer()->error() . "\n";
	}
	return $return;
}

/** Find unique identifier of a row
* @param string[] $row
* @param Index[] $indexes
* @return string[]|void null if there is no unique identifier
*/
function unique_array(?array $row, array $indexes) {
	foreach ($indexes as $index) {
		if (preg_match("~^(PRIMARY|UNIQUE)$~", $index["type"]) && !$index["partial"] && !$index["invalid"]) {
			$return = array();
			foreach ($index["columns"] as $key) {
				if (!isset($row[$key])) { // NULL is ambiguous
					continue 2;
				}
				$return[$key] = $row[$key];
			}
			return $return;
		}
	}
}

/** Apply a function sent in the URL to a column identifier, ignore an unsupported function
* @param string $column escaped column identifier
* @param Field $field
*/
function where_function(?string $fun, string $column, array $field): string {
	if ($fun == "md5") { // used for values too long for the URL
		return driver()->md5($column, $field) ?: $column; // $column as for the other unknown functions
	}
	return (in_array($fun, driver()->functions) || in_array($fun, driver()->grouping) ? apply_sql_function($fun, $column) : $column);
}

/** Create SQL condition from parsed query string
* @param array{where:string[], null:list<string>, fun:string[], col:string[], val:string[]} $where parsed query string
* @param Field[] $fields
*/
function where(array $where, array $fields = array()): string {
	$return = array();
	foreach ((array) $where["where"] as $key => $val) {
		$key = bracket_escape($key, true); // true - back
		$column = idf_escape($key);
		$field = idx($fields, $key, array());
		$field_type = $field["type"];
		$is_binary = $field && (is_blob($field) || preg_match('~binary~', $field_type));
		$return[] = $column
			. ($is_binary && !is_utf8($val) ? " = " . driver()->quoteBinary($val) // the value is not converted to hexadecimal
				: (JUSH == "sql" && $field_type == "json" ? " = CAST(" . q($val) . " AS JSON)"
				: (JUSH == "pgsql" && preg_match('~^jsonb?$~', $field["full_type"]) ? "::jsonb = " . q($val) . "::jsonb"
				: (JUSH == "pgsql" && preg_match('~\.~', $field_type) ? "::text = " . q($val) // a type outside search_path, e.g. public.hstore, has its = operator outside it too
				: (JUSH == "sql" && is_numeric($val) && preg_match('~\.~', $val) ? " LIKE " . q($val) // LIKE because of floats but slow with ints
				: (JUSH == "mssql" && !preg_match('~datetime|^timestamp$~', $field_type) ? " LIKE " . q(preg_replace('~[_%[]~', '[\0]', $val)) // LIKE because of text
				: " = " . unconvert_field($field, q($val))))))))
		; //! enum and set
		if (JUSH == "sql" && preg_match('~char|text~', $field_type) && preg_match("~[^ -@]~", $val)) { // not just [a-z] to catch non-ASCII characters
			$return[] = "$column = " . q($val) . " COLLATE " . charset(connection()) . "_bin";
		}
	}
	foreach ((array) $where["null"] as $key) {
		$return[] = idf_escape($key) . " IS NULL";
	}
	// a condition with a function is indexed, the same column can be selected with two functions
	foreach ((array) $where["col"] as $i => $col) {
		$val = idx($where["val"], $i); // null if the value is NULL, the function is applied to the column in both cases
		$return[] = where_function(idx($where["fun"], $i), idf_escape($col), idx($fields, $col, array()))
			. ($val !== null ? " = " . q($val) : " IS NULL")
		;
	}
	return implode(" AND ", $return);
}

/** Get names of columns used in the WHERE condition in the URL
* @param Field[] $fields
* @return array<string, bool> keys are column names
* @uses $_GET["where"]
* @uses $_GET["null"]
* @uses $_GET["col"]
*/
function where_columns(array $fields): array {
	$return = array();
	foreach ((array) $_GET["null"] as $key) {
		$return[$key] = true;
	}
	foreach (array_keys((array) $_GET["where"]) as $key) {
		$return[bracket_escape($key, true)] = true; // true - back
	}
	foreach ((array) $_GET["col"] as $col) {
		$return[$col] = true;
	}
	return array_intersect_key($return, $fields); // the URL can contain a non-existent column
}

/** Create SQL condition from query string
* @param Field[] $fields
*/
function where_check(string $val, array $fields = array()): string {
	parse_str($val, $check);
	return where($check, $fields);
}

/** Create query string where condition from value
* @param int $i condition order
* @param string $column column identifier
*/
function where_link(int $i, string $column, ?string $value, string $operator = "="): string {
	$op = ($value !== null ? $operator : "IS NULL");
	return "&where[$i][col]=" . url_escape($column)
		// the first operator doesn't have to be sent, selectSearchProcess() uses it for a missing one
		. ($op != first(adminer()->operators()) ? "&where[$i][op]=" . url_escape($op) : "")
		. "&where[$i][val]=" . url_escape($value)
	;
}

/** Get select clause for convertible fields
* @param mixed[] $columns only keys are used
* @param Field[] $fields
* @param list<string> $select
*/
function convert_fields(array $columns, array $fields, array $select = array()): string {
	$return = "";
	foreach ($columns as $key => $val) {
		if ($select && !in_array(idf_escape($key), $select)) {
			continue;
		}
		$as = convert_field($fields[$key]);
		if ($as) {
			$return .= ", $as AS " . idf_escape($key);
		}
	}
	return $return;
}

/** Get path for a cookie */
function cookie_path(): string {
	return strtr(preg_replace('~\?.*~', '', $_SERVER["REQUEST_URI"]), array(";" => "%3B", "," => "%2C"));
}

/** Set cookie valid on current path
* @param int $lifetime number of seconds, 0 for session cookie, 2592000 - 30 days
*/
function cookie(string $name, ?string $value, int $lifetime = 2592000): void {
	header(
		"Set-Cookie: $name=" . rawurlencode($value)
			. ($lifetime ? "; expires=" . gmdate("D, d M Y H:i:s", time() + $lifetime) . " GMT" : "")
			. "; path=" . cookie_path()
			. (HTTPS ? "; secure" : "")
			. ($name == "adminer_import" ? "" : "; HttpOnly")
			. "; SameSite=lax",
		false
	);
}

/** Get plain text of a PHP error message */
function php_error_text(string $error): string {
	return (ini_bool("html_errors") ? html_entity_decode(strip_tags($error)) : $error); // docref_root adds a link after the function
}

/** Call a function and get the warnings and notices it raised instead of printing them
* @param callable(): void $callback
* @return list<string> plain text without the function name
*/
function php_errors(callable $callback): array {
	$errors = array();
	set_error_handler(function ($errno, $error) use (&$errors) {
		$errors[] = preg_replace('~^\w+\([^)]*\)( \[[^]]*])?:\s*~', '', php_error_text($error)); // the arguments can contain a password, e.g. the URL
		return true;
	}, E_WARNING | E_NOTICE);
	$callback();
	restore_error_handler();
	return $errors;
}

/** Get contents from URL
* @param resource $context
* @return array{0: string, 1: string, 2: list<string>, 3: string} [$contents, $status, $headers, $error]
*/
function get_url(string $url, $context): array {
	$errors = php_errors(function () use ($url, $context, &$return, &$headers) {
		$http_response_header = null; // assigning it avoids deprecating the predefined locally scoped variable in PHP 8.4, file_get_contents() overwrites it in older versions
		$return = file_get_contents($url, false, $context);
		$headers = (function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header);
	});
	return array(
		$return,
		(preg_match('~^HTTP/[\d.]+ (\d+)~', idx($headers, 0, ''), $match) ? $match[1] : ''),
		(array) $headers,
		($return === false ? implode("\n", $errors) : ''),
	);
}

/** Decode JSON like json_decode() but keep the text of the numbers which a float would round
* @return mixed pass a scalar to json_scalar() and the rest to json_encode_exact()
*/
function json_decode_exact(string $json) {
	// equivalent escapes of \ and " make a string "[^"]*" which doesn't exceed pcre.backtrack_limit without JIT
	$json = str_replace(array('\\\\', '\\"'), array('\\u005c', '\\u0022'), $json);
	// a number is decoded as a string beginning with U+0001, a string beginning with U+0001 gets another one
	$json = preg_replace('~"(\\\\u0001[^"]*+")|"[^"]*+"(*SKIP)(*FAIL)~', '"\\\\u0001$1', $json);
	return json_decode(preg_replace('~"[^"]*+"(*SKIP)(*FAIL)|-?\d[-+.\deE]*+~', '"\\\\u0001$0"', $json));
}

/** Get a scalar decoded by json_decode_exact(), a number as a string
* @param scalar|null $val
* @return scalar|null
*/
function json_scalar($val) {
	return (is_string($val) && substr($val, 0, 1) == "\1" ? substr($val, 1) : $val);
}

/** Encode a value decoded by json_decode_exact() with the original text of the numbers
* @param mixed $val
*/
function json_encode_exact($val, int $flags = 0): string {
	// json_encode() escapes control characters so they can temporarily replace the escapes of \ and ", see json_decode_exact()
	$json = str_replace(array('\\\\', '\\"'), array("\2", "\3"), json_encode($val, $flags));
	// the string U+0001 + "1.5" is the number 1.5, U+0001 + U+0001 + "x" is the string U+0001 + "x"
	$json = preg_replace('~"\\\\u0001(-?\d[^"\\\\]*)"|(")\\\\u0001(\\\\u0001[^"]*+")|"[^"]*+"(*SKIP)(*FAIL)~', '$1$2$3', $json);
	return str_replace(array("\2", "\3"), array('\\\\', '\\"'), $json);
}

/** Get settings stored in a cookie
* @return mixed[]
*/
function get_settings(string $cookie): array {
	parse_str($_COOKIE[$cookie], $settings);
	return $settings;
}

/** Get setting stored in a cookie
* @param mixed $default
* @return mixed
*/
function get_setting(string $key, string $cookie = "adminer_settings", $default = null) {
	return idx(get_settings($cookie), $key, $default);
}

/** Store settings to a cookie
* @param mixed[] $settings
*/
function save_settings(array $settings, string $cookie = "adminer_settings"): void {
	$value = http_build_query($settings + get_settings($cookie));
	cookie($cookie, $value);
	$_COOKIE[$cookie] = $value;
}

/** Restart stopped session */
function restart_session(): void {
	if (!ini_bool("session.use_cookies") && session_status() == PHP_SESSION_NONE) {
		session_start();
	}
}

/** Stop session if possible */
function stop_session(bool $force = false): void {
	$use_cookies = ini_bool("session.use_cookies");
	if (!$use_cookies || $force) {
		session_write_close(); // improves concurrency if a user opens several pages at once, may be restarted later
		if ($use_cookies && ini_set("session.use_cookies", '0') === false) {
			session_start();
		}
	}
}

/** Get session variable for current server
* @return mixed
*/
function &get_session(string $key) {
	return $_SESSION[$key][DRIVER][SERVER][$_GET["username"]];
}

/** Set session variable for current server
* @param mixed $val
*/
function set_session(string $key, $val): void {
	$_SESSION[$key][DRIVER][SERVER][$_GET["username"]] = $val; // used also in auth.inc.php
}

/** Get authenticated URL */
function auth_url(string $vendor, ?string $server, string $username, ?string $db = null): string {
	$uri = remove_from_uri(implode("|", array_keys(SqlDriver::$drivers))
		. "|username|ext|"
		. ($db !== null ? "db|" : "")
		. ($vendor == 'mssql' || $vendor == 'pgsql' ? "" : "ns|") // we don't have access to support() here
		. session_name())
	;
	preg_match('~([^?]*)\??(.*)~', $uri, $match);
	return "$match[1]?"
		. (sid() ? SID . "&" : "")
		. ($_GET["ext"] ? "ext=" . url_escape($_GET["ext"]) . "&" : "")
		. ($vendor != "server" || $server != "" ? url_escape($vendor) . "=" . url_escape($server) . "&" : "")
		. "username=" . url_escape($username)
		. ($db != "" ? "&db=" . url_escape($db) : "")
		. ($match[2] ? "&$match[2]" : "")
	;
}

/** Find whether it is an AJAX request */
function is_ajax(): bool {
	return ($_SERVER["HTTP_X_REQUESTED_WITH"] == "XMLHttpRequest");
}

/** Send Location header and exit
* @param ?string $location null to only set a message
* @return ($location is null ? void : never)
*/
function redirect(?string $location, ?string $message = null, int $status = 303): void {
	if ($message !== null) {
		restart_session();
		$_SESSION["messages"][preg_replace('~^[^?]*~', '', ($location !== null ? $location : $_SERVER["REQUEST_URI"]))][] = $message;
	}
	if ($location !== null) {
		if ($location == "") {
			$location = ".";
		}
		header("Location: $location", true, $status);
		exit;
	}
}

/** Execute query and redirect if successful
* @param bool $redirect
*/
function query_redirect(string $query, ?string $location, string $message, $redirect = true, bool $execute = true, bool $failed = false, string $time = ""): bool {
	if ($execute) {
		$start = microtime(true);
		$failed = !connection()->query($query);
		$time = format_time($start);
	}
	$sql = ($query ? adminer()->messageQuery($query, $time, $failed) : "");
	if ($failed) {
		adminer()->error .= adminer()->error() . $sql . script("messagesPrint();") . "<br>";
		return false;
	}
	if ($redirect) {
		redirect($location, $message . $sql);
	}
	return true;
}

class Queries {
	/** @var string[] */ static array $queries = array();
	static float $start = 0;
}

/** Remember query to print it by queries_redirect()
* @param string $query end with ';' to use DELIMITER
*/
function remember_query(string $query): void {
	if (!Queries::$start) {
		Queries::$start = microtime(true);
	}
	Queries::$queries[] = (driver()->delimiter != ';' ? $query : (preg_match('~;$~', $query) ? "DELIMITER ;;\n$query;\nDELIMITER " : $query) . ";");
}

/** Execute and remember query
* @param string $query end with ';' to use DELIMITER
* @return Result|bool
*/
function queries(string $query) {
	remember_query($query);
	return connection()->query($query);
}

/** Apply command to all array items
* @param list<string> $tables
* @param callable(string):string $escape
*/
function apply_queries(string $query, array $tables, $escape = 'Adminer\table'): bool {
	foreach ($tables as $table) {
		if (!queries("$query " . $escape($table))) {
			return false;
		}
	}
	return true;
}

/** Redirect by remembered queries
* @param bool $redirect
*/
function queries_redirect(?string $location, string $message, $redirect): bool {
	$queries = implode("\n", Queries::$queries);
	$time = format_time(Queries::$start);
	return query_redirect($queries, $location, $message, $redirect, false, !$redirect, $time);
}

/** Format elapsed time
* @param float $start output of microtime(true)
* @return string HTML code
*/
function format_time(float $start): string {
	return lang(2, max(0, microtime(true) - $start));
}

/** Get URI relative to the current directory, REQUEST_URI by default */
function relative_uri(string $uri = ''): string {
	return preg_replace_callback('~^[^?]*~', function ($match) {
		// ':' in the filename would make the relative URI look like an absolute one; not in the query string which may contain it verbatim
		return str_replace(":", "%3A", $match[0]);
	}, preg_replace('~^[^?]*/([^?]*)~', '\1', ($uri ?: $_SERVER["REQUEST_URI"])));
}

/** Remove parameter from query string */
function remove_from_uri(string $param = ""): string {
	return substr(preg_replace("~(?<=[?&])($param" . (SID ? "" : "|" . session_name()) . ")=[^&]*&~", '', relative_uri() . "&"), 0, -1);
}

/** Get contents of all files sent in one field
* @return int|list<array{string, string}>|null null if the file was not sent at all, int for error, [$filename, $content] pairs otherwise
*/
function get_files(string $name, bool $decompress = false) {
	$file = $_FILES[$name];
	if (!$file) {
		return null;
	}
	foreach ($file as $key => $val) {
		$file[$key] = (array) $val;
	}
	$return = array();
	foreach ($file["error"] as $key => $error) {
		if ($error) {
			return $error;
		}
		$filename = $file["name"][$key];
		$tmp_name = $file["tmp_name"][$key];
		$content = file_get_contents(
			$decompress && preg_match('~\.gz$~', $filename)
			? "compress.zlib://$tmp_name"
			: $tmp_name
		); //! may not be reachable because of open_basedir
		if ($decompress) {
			$start = substr($content, 0, 3);
			if (function_exists("iconv") && preg_match("~^\xFE\xFF|^\xFF\xFE~", $start)) { // not ternary operator to save memory
				$content = iconv("utf-16", "utf-8", $content);
			} elseif ($start == "\xEF\xBB\xBF") { // UTF-8 BOM
				$content = substr($content, 3);
			}
		}
		$return[] = array($filename, $content);
	}
	return $return;
}

/** Get file contents from $_FILES
* @return int|string|null null if the file was not sent at all, int for error, string otherwise
*/
function get_file(string $key, bool $decompress = false, string $delimiter = "") {
	$files = get_files($key, $decompress);
	if (!is_array($files)) {
		return $files;
	}
	$return = '';
	foreach ($files as $file) {
		$content = $file[1];
		$return .= $content;
		if ($delimiter) {
			$return .= (preg_match("($delimiter\\s*\$)", $content) ? "" : $delimiter) . "\n\n";
		}
	}
	return $return;
}

/** Determine upload error */
function upload_error(?int $error): string {
	$max_size = ($error == UPLOAD_ERR_INI_SIZE ? ini_get("upload_max_filesize") : 0); // post_max_size is checked in index.php
	return ($error ? lang(3) . ($max_size ? " " . lang(4, $max_size) : "") : lang(5));
}

/** Check whether the string is in UTF-8 */
function is_utf8(?string $val): bool {
	// don't print control chars except \t\r\n
	return (preg_match('~~u', $val) && !preg_match('~[\0-\x8\xB\xC\xE-\x1F]~', $val));
}

/** Get the number of characters in a UTF-8 string */
function utf8_length(string $val): int {
	return strlen(preg_replace('~[\x80-\xBF]~', '', $val)); // the continuation bytes of a multi-byte character
}

/** Format decimal number
* @param float|numeric-string $val
*/
function format_number($val): string {
	preg_match('~^#+([^#0]+)(?:(#+)\1)?(#*0)$~u', lang(6), $match); // CLDR pattern: separator, group repeated to the left, rightmost group
	$size = strlen($match[3]);
	$return = number_format($val, 0, ".", "");
	$return = preg_replace('~\B(?=(\d{' . (strlen($match[2]) ?: $size) . '})*\d{' . $size . '}$)~', $match[1], $return); // \B doesn't match after the sign
	return strtr($return, preg_split('~~u', lang(7), -1, PREG_SPLIT_NO_EMPTY));
}

/** Format a numeric value of table status
* @param TableStatus $table_status
* @return string HTML code
*/
function format_status(array $table_status, string $key): string {
	$val = idx($table_status, $key, '?'); // "?" if the value is not known yet, null if it doesn't apply to the table
	if (!is_numeric($val)) {
		return h($val);
	}
	if ($val < 0) {
		return '?'; // PostgreSQL returns -1 for a table which was never analyzed
	}
	// these engines estimate the number of rows, even 0 can be reported for a non-empty table
	$approximate = ($key == "Rows" && (JUSH == "sqlite" || $table_status["Engine"] == (JUSH == "pgsql" ? "table" : "InnoDB")));
	$val = in_array($key, array("Data_length", "Index_length", "Data_free")) ? adminer()->formatSizeValue($val) : format_number($val);
	return ($approximate ? "~ " : "") . $val;
}

/** Generate friendly URL */
function friendly_url(string $val): string {
	// used for blobs and export
	return preg_replace('~\W~i', '-', $val);
}

/** Get status of a single table and fall back to name on error
* @return TableStatus one element from table_status()
*/
function table_status1(string $table, bool $fast = false): array {
	$return = table_status($table, $fast);
	return ($return ? reset($return) : array("Name" => $table));
}

/** Find out foreign keys for each column
* @return list<ForeignKey>[] [$col => []]
*/
function column_foreign_keys(string $table): array {
	$return = array();
	foreach (adminer()->foreignKeys($table) as $foreign_key) {
		foreach ($foreign_key["source"] as $val) {
			$return[$val][] = $foreign_key;
		}
	}
	return $return;
}

/** Compute fields() from $_POST edit data in drivers without a schema
* @return Field[] same as fields()
*/
function fields_from_edit(): array {
	$return = array();
	foreach ((array) $_POST["field_keys"] as $key => $val) {
		if ($val != "") {
			$val = bracket_escape($val);
			$_POST["function"][$val] = $_POST["field_funs"][$key];
			$_POST["fields"][$val] = $_POST["field_vals"][$key];
		}
	}
	foreach ((array) $_POST["fields"] as $key => $val) {
		$name = bracket_escape($key, true); // true - back
		$return[$name] = array(
			"field" => $name,
			"full_type" => "",
			"type" => "",
			"privileges" => array("insert" => 1, "update" => 1, "where" => 1, "order" => 1),
			"null" => true,
			"auto_increment" => ($name == driver()->primary),
		);
	}
	return $return;
}

/** Send headers for export
* @return string extension
*/
function dump_headers(string $identifier, bool $multi_table = false): string {
	$return = adminer()->dumpHeaders($identifier, $multi_table);
	$output = $_POST["output"];
	if ($output != "text" || $return == "tar") { // the browser can't display a TAR archive, without the header it would save it as download.tar
		$compression = ($output != "text" && $output != "file" && preg_match('~^[0-9a-z]+$~', $output) ? ".$output" : "");
		header("Content-Disposition: attachment; filename=" . adminer()->dumpFilename($identifier) . ".$return$compression");
	}
	session_write_close();
	if (!ob_get_level()) {
		ob_start(null, 4096);
	}
	ob_flush();
	flush();
	return $return;
}

/** Print CSV row
* @param string[] $row
*/
function dump_csv(array $row): void {
	$tsv = $_POST["format"] == "tsv";
	foreach ($row as $key => $val) {
		if (preg_match('~["\n]|^0[^.]|\.\d*0$|' . ($tsv ? '\t' : '[,;]|^$') . '~', $val)) {
			$row[$key] = '"' . str_replace('"', '""', $val) . '"';
		}
	}
	echo implode(($_POST["format"] == "csv" ? "," : ($tsv ? "\t" : ";")), $row) . "\r\n";
}

/** Split CSV data to rows and values
* @return list<list<string>> values as they are in the file, quoted values keep the quotes
*/
function parse_csv(string $csv, string $separator): array {
	$return = array();
	preg_match_all('~(?>"[^"]*"|[^"\r\n]+)+~', $csv, $matches); // a quoted value can contain a newline
	foreach ($matches[0] as $row) {
		preg_match_all("~((?>\"[^\"]*\")+|[^$separator]*)$separator~", $row . $separator, $matches2);
		$return[] = $matches2[1];
	}
	return $return;
}

/** Get value of a CSV field */
function csv_value(string $val): string {
	return (preg_match('~^".*"$~s', $val) ? idf_unescape($val) : $val);
}

/** Apply SQL function
* @param string $column escaped column identifier
*/
function apply_sql_function(?string $function, string $column): string {
	return ($function ? ($function == "unixepoch" ? "DATETIME($column, '$function')" : ($function == "count distinct" ? "COUNT(DISTINCT " : strtoupper("$function(")) . "$column)") : $column);
}

/** Get path of the temporary directory */
function get_temp_dir(): string {
	return ini_get("upload_tmp_dir") ?: sys_get_temp_dir(); // session_save_path() may contain other storage path
}

/** Open and exclusively lock a file
* @return resource|void null for error
*/
function file_open_lock(string $filename) {
	if (is_link($filename)) {
		return; // https://cwe.mitre.org/data/definitions/61.html
	}
	$fp = @fopen($filename, "c+"); // @ - may not be writable
	if (!$fp) {
		return;
	}
	@chmod($filename, 0660); // @ - may not be permitted
	if (!flock($fp, LOCK_EX)) {
		fclose($fp);
		return;
	}
	return $fp;
}

/** Write and unlock a file
* @param resource $fp
*/
function file_write_unlock($fp, string $data): void {
	rewind($fp);
	fwrite($fp, $data);
	ftruncate($fp, strlen($data));
	file_unlock($fp);
}

/** Unlock and close a file
* @param resource $fp
*/
function file_unlock($fp): void {
	flock($fp, LOCK_UN);
	fclose($fp);
}

/** Get first element of an array
* @param mixed[] $array
* @return mixed false if not found
*/
function first(array $array) {
	// reset(f()) triggers a notice
	return reset($array);
}

/** Read password from file adminer.key in temporary directory or create one
* @return string '' if the file can not be created
*/
function password_file(bool $create): string {
	$filename = get_temp_dir() . "/adminer.key";
	if (!$create && !file_exists($filename)) {
		return '';
	}
	$fp = file_open_lock($filename);
	if (!$fp) {
		return '';
	}
	$return = stream_get_contents($fp);
	if (!$return) {
		$return = rand_string();
		file_write_unlock($fp, $return);
	} else {
		file_unlock($fp);
	}
	return $return;
}

/** Get a random string
* @return string 32 hexadecimal characters
*/
function rand_string(): string {
	return (function_exists('random_bytes') ? bin2hex(random_bytes(16)) : md5(uniqid(strval(mt_rand()), true)));
}

/** Format value to use in select
* @param string|string[]|list<string[]> $val
* @param array{type: string, full_type?: string} $field
* @param ?numeric-string $text_length
* @param list<string> $patterns regular expressions to highlight
* @return string HTML
*/
function select_value($val, string $link, array $field, ?string $text_length, array $patterns = array()): string {
	if (is_array($val)) {
		$return = "";
		if (array_filter($val, 'is_array') == array_values($val)) { // list of arrays
			$keys = array();
			foreach ($val as $v) {
				$keys += array_fill_keys(array_keys($v), null);
			}
			foreach (array_keys($keys) as $k) {
				$return .= "<th>" . h($k);
			}
			foreach ($val as $v) {
				$return .= "<tr>";
				foreach (array_merge($keys, $v) as $v2) {
					$return .= "<td>" . select_value($v2, $link, $field, $text_length, $patterns);
				}
			}
		} else {
			foreach ($val as $k => $v) {
				$return .= "<tr>"
					. ($val != array_values($val) ? "<th>" . h($k) : "")
					. "<td>" . select_value($v, $link, $field, $text_length, $patterns)
				;
			}
		}
		return "<table>$return</table>";
	}
	if (!$link) {
		$link = adminer()->selectLink($val, $field);
	}
	if ($link === null) {
		if (is_mail($val)) {
			$link = "mailto:$val";
		}
		if (is_url($val)) {
			$link = $val; // IE 11 and all modern browsers hide referrer
		}
	}
	$val = driver()->value($val, $field);
	$return = adminer()->editVal($val, $field);
	if ($return !== null) {
		if (!is_utf8($return)) {
			$return = "\0"; // htmlspecialchars of binary data returns an empty string
		} elseif ($text_length != "" && is_shortable($field)) {
			// usage of LEFT() would reduce traffic but complicate query - expected average speedup: .001 s VS .01 s on local network
			$return = shorten_utf8($return, max(0, +$text_length), "", $patterns);
		} else {
			$return = highlight_matches($return, $patterns);
		}
	}
	return adminer()->selectVal($return, $link, $field, $val);
}

/** Check whether the field type is blob or equivalent
* @param array{type: string} $field
*/
function is_blob(array $field): bool {
	return preg_match('~blob|bytea|raw|file' . (JUSH == "mssql" ? '|binary|image' : '') . '~', $field["type"])
		&& !in_array($field["type"], idx(driver()->structuredTypes(), lang(0), array()));
}

/** Check whether the field is an identity column which the database doesn't allow to update
* @param Field $field
*/
function is_identity_always(array $field): bool {
	return $field["auto_increment"] && (JUSH == "mssql" || $field["default"] == "GENERATED ALWAYS AS IDENTITY");
}

/** Check whether the string is e-mail address */
function is_mail(?string $email): bool {
	$atom = '[-a-z0-9!#$%&\'*+/=?^_`{|}~]'; // characters of local-name
	$domain = '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])'; // one domain component
	$pattern = "$atom+(\\.$atom+)*@($domain?\\.)+$domain";
	return is_string($email) && preg_match("(^$pattern(,\\s*$pattern)*\$)i", $email);
}

/** Check whether the string is URL address */
function is_url(?string $string): bool {
	$domain = '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])'; // one domain component //! IDN
	return preg_match("~^((https?):)?//($domain?\\.)+$domain(:\\d+)?(/\\S*)?(\\?\\S*)?(#\\S*)?\$~iD", $string); //! restrict path, query and fragment characters
}

/** Check whether the string is an IPv6 address */
function is_ipv6(string $address): bool {
	$group = '[\da-f]{1,4}';
	$ipv4 = '\d{1,3}(\.\d{1,3}){3}'; // the last group can be written as IPv4
	// some too long compressed forms are accepted, the point is to reject an address which a client could split to a host and a port
	return preg_match("~^(($group:){7}$group|($group:){6}$ipv4|(($group:)*$group)?::(($group:)*($group|$ipv4))?)$~iD", $address);
}

/** Check if field should be shortened
* @param array{type: string} $field
*/
function is_shortable(array $field): bool {
	return !preg_match('~' . number_type() . '|date|time|year~', $field["type"]);
}

/** Get the host to be used in a URL, an IPv6 address is put in brackets */
function url_host(string $host): string {
	return (strpos($host, ":") !== false ? "[$host]" : $host);
}

/** Fill the missing parts of a server name
* @param array<string, ?string> $parts
* @return Server
*/
function server_parts(array $parts): array {
	return array(
		"scheme" => (string) $parts["scheme"],
		"host" => (string) $parts["host"],
		"port" => (string) $parts["port"],
		"socket" => (string) $parts["socket"],
		"path" => (string) $parts["path"],
	);
}

/** Split server into scheme, host, port, socket and path
* @return Server|null null for an invalid server
*/
function parse_server(string $server): ?array {
	if ($server == "") {
		return server_parts(array());
	}
	if ($server[0] == ":" && !is_ipv6($server)) { // :3307 | :/tmp/mysql.sock
		$rest = substr($server, 1);
		if (preg_match('~^\d+$~D', $rest)) {
			return server_parts(array("port" => $rest));
		}
		return (preg_match('~^/[-\w.:/]*$~D', $rest) ? server_parts(array("socket" => $rest)) : null); // the socket can contain : e.g. /cloudsql/project:region:instance
	}
	$scheme = "";
	if (preg_match('~^([-+.\w]+)://~', $server, $match)) {
		$scheme = strtolower($match[1]);
		$server = substr($server, strlen($match[0]));
	}
	if (preg_match('~^\[(.+)](:(\d+))?(/[-\w./]*)?$~D', $server, $match)) { // [IPv6]
		return (is_ipv6($match[1])
			? server_parts(array("scheme" => $scheme, "host" => $match[1], "port" => $match[3], "path" => $match[4]))
			: null
		);
	}
	if (is_ipv6($server)) { // ::1 | ssl://::1
		return server_parts(array("scheme" => $scheme, "host" => $server));
	}
	if (preg_match('~^(/[-\w./]*)(:(\d+))?$~D', $server, $match)) { // /tmp - PostgreSQL socket directory
		return server_parts(array("scheme" => $scheme, "host" => $match[1], "port" => $match[3]));
	}
	return (preg_match('~^([-\w.]*)(:(\d+))?(/[-\w./]*)?$~D', $server, $match) // host:port/path
		? server_parts(array("scheme" => $scheme, "host" => $match[1], "port" => $match[3], "path" => $match[4]))
		: null
	);
}

/** Get query to compute number of found rows
* @param list<string> $where
* @param list<string> $group
*/
function count_rows(string $table, array $where, bool $is_group, array $group): string {
	$query = " FROM " . table($table) . ($where ? " WHERE " . implode(" AND ", $where) : "");
	return ($is_group && (JUSH == "sql" || count($group) == 1)
		? "SELECT COUNT(DISTINCT " . implode(", ", $group) . ")$query"
		: "SELECT COUNT(*)" . ($is_group ? " FROM (SELECT 1$query GROUP BY " . implode(", ", $group) . ") x" : $query)
	);
}

/** Run query with the execution time limited by the driver if it supports it
* @return string[]
*/
function slow_query(string $query): array {
	$slow_query = driver()->slowQuery($query, adminer()->queryTimeout());
	ob_flush();
	flush();
	return @get_key_vals(($slow_query ?: $query), null, false); // @ - may time out
}

/** Generate BREACH resistant CSRF token */
function get_token(): string {
	$rand = rand_string();
	return bin2hex($rand ^ "$_SESSION[token]") . ":$rand"; // string ^ null or int is a TypeError, verify_token() rejects such tokens
}

/** Verify if supplied CSRF token is valid */
function verify_token(): bool {
	list($token, $rand) = explode(":", $_POST["token"]);
	$secret = $_SESSION["token"]; // not set before login, an integer in sessions from Adminer 6.3.0 and older
	// string ^ string is as long as the shorter operand, a short $rand would compare only a part of the secret
	return is_string($secret) && strlen($rand) == strlen($secret) && bin2hex($rand ^ $secret) === $token && in_array($_SERVER["HTTP_SEC_FETCH_SITE"], array("", "same-origin"));
}

?>
<?php
/** Get characters used in compressed string */
function compress_alphabet(): string {
	// this doesn't need escaping in single-quoted PHP string and survives stripping trailing whitespace
	return strtr(implode(range('"', '~')), "'\\", "!\n");
}

// used in compiled version
function decompress_string(string $string, string $dictionary = ""): string {
	// convert string to bytes; 2 chars from a 93-symbol alphabet hold 13 bits
	$alphabet = array_flip(str_split(compress_alphabet()));
	$length = strlen($string);
	$valid = ($length ? 13 * ($length - 1) / 2 - $alphabet[$string[0]] : 0); // number of data bits; first char stores the count of padding bits
	$binary = "";
	$rest = 0;
	$rest_length = 0;
	for ($i=1; $i < $length; $i += 2) {
		$rest = ($rest << 13) + $alphabet[$string[$i]] * 93 + $alphabet[$string[$i + 1]];
		$rest_length += 13;
		while ($rest_length >= 8 && $valid >= 8) {
			$rest_length -= 8;
			$valid -= 8;
			$binary .= chr($rest >> $rest_length);
			$rest &= (1 << $rest_length) - 1;
		}
	}
	if ($binary == "") {
		return "";
	}
	if ($dictionary != "" && function_exists('inflate_init')) { // gzinflate() doesn't accept a dictionary, inflate_init() is available since PHP 7
		return inflate_add(inflate_init(ZLIB_ENCODING_RAW, array('dictionary' => $dictionary)), $binary, ZLIB_FINISH);
	}
	return ($dictionary == "" && function_exists('gzinflate') ? gzinflate($binary) : inflate($binary, $dictionary));
}

/** Decompress a raw deflate stream (RFC 1951) */
function inflate(string $binary, string $dictionary = ""): string {
	// used when the zlib extension is missing
	$length_bases = array(3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31, 35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258);
	$length_extras = array(0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0);
	$dist_bases = array(1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193, 257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577);
	$dist_extras = array(0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6, 7, 7, 8, 8, 9, 9, 10, 10, 11, 11, 12, 12, 13, 13);
	$return = $dictionary; // a preset dictionary is a pre-filled sliding window, distances are counted from the end of $return
	$pos = 0;
	do {
		$final = inflate_bits($binary, $pos, 1);
		$type = inflate_bits($binary, $pos, 2);
		if (!$type) { // uncompressed block
			$pos = ($pos + 7) & ~7; // skip to a byte boundary
			$length = inflate_bits($binary, $pos, 16);
			$pos += 16; // one's complement of the length
			$return .= substr($binary, $pos >> 3, $length);
			$pos += $length << 3;
		} else {
			if ($type == 1) { // fixed Huffman codes
				$lit_lengths = array_merge(array_fill(0, 144, 8), array_fill(0, 112, 9), array_fill(0, 24, 7), array_fill(0, 8, 8));
				$dist_lengths = array_fill(0, 30, 5);
			} else { // dynamic Huffman codes
				$lit_count = inflate_bits($binary, $pos, 5) + 257;
				$dist_count = inflate_bits($binary, $pos, 5) + 1;
				$order = array(16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15);
				$meta_lengths = array_fill(0, 19, 0);
				$meta_count = inflate_bits($binary, $pos, 4) + 4;
				for ($i = 0; $i < $meta_count; $i++) {
					$meta_lengths[$order[$i]] = inflate_bits($binary, $pos, 3);
				}
				$meta_table = inflate_table($meta_lengths);
				$lengths = array();
				while (count($lengths) < $lit_count + $dist_count) {
					$symbol = inflate_symbol($binary, $pos, $meta_table);
					if ($symbol == 16) {
						$lengths = array_merge($lengths, array_fill(0, inflate_bits($binary, $pos, 2) + 3, end($lengths)));
					} elseif ($symbol == 17) {
						$lengths = array_merge($lengths, array_fill(0, inflate_bits($binary, $pos, 3) + 3, 0));
					} elseif ($symbol == 18) {
						$lengths = array_merge($lengths, array_fill(0, inflate_bits($binary, $pos, 7) + 11, 0));
					} else {
						$lengths[] = $symbol;
					}
				}
				$lit_lengths = array_slice($lengths, 0, $lit_count);
				$dist_lengths = array_slice($lengths, $lit_count);
			}
			$lit_table = inflate_table($lit_lengths);
			$dist_table = inflate_table($dist_lengths);
			while (($symbol = inflate_symbol($binary, $pos, $lit_table)) != 256) {
				if ($symbol < 256) {
					$return .= chr($symbol);
				} else {
					$length = $length_bases[$symbol - 257] + inflate_bits($binary, $pos, $length_extras[$symbol - 257]);
					$dist_symbol = inflate_symbol($binary, $pos, $dist_table);
					$offset = strlen($return) - $dist_bases[$dist_symbol] - inflate_bits($binary, $pos, $dist_extras[$dist_symbol]);
					for ($i = 0; $i < $length; $i++) { // the copied area can overlap with the produced area
						$return .= $return[$offset + $i];
					}
				}
			}
		}
	} while (!$final);
	return ($dictionary == "" ? $return : substr($return, strlen($dictionary)));
}

/** Read the given number of bits, least significant first, and advance the bit position */
function inflate_bits(string $binary, int &$pos, int $count): int {
	$return = 0;
	for ($i = 0; $i < $count; $i++) {
		$return += ((ord($binary[$pos >> 3]) >> ($pos & 7)) & 1) << $i;
		$pos++;
	}
	return $return;
}

/** Create a canonical Huffman decoding table
* @param int[] $lengths code lengths indexed by symbol
* @return int[][] symbols indexed by code length and code
*/
function inflate_table(array $lengths): array {
	$table = array();
	$code = 0;
	for ($bits = 1; $bits <= max($lengths); $bits++) {
		foreach ($lengths as $symbol => $length) {
			if ($length == $bits) {
				$table[$bits][$code] = $symbol;
				$code++;
			}
		}
		$code <<= 1;
	}
	return $table;
}

/** Read one Huffman-coded symbol and advance the bit position
* @param int[][] $table
*/
function inflate_symbol(string $binary, int &$pos, array $table): int {
	$code = 0;
	$bits = 0;
	do {
		$code = ($code << 1) + inflate_bits($binary, $pos, 1);
		$bits++;
	} while (!isset($table[$bits][$code]));
	return $table[$bits][$code];
}

?>
<?php
/** Return <script> element */
function script(string $source, string $trailing = "\n"): string {
	return "<script" . nonce() . ">$source</script>$trailing";
}

/** Return <script src> element */
function script_src(string $url, bool $defer = false): string {
	return "<script src='" . h($url) . "'" . nonce() . ($defer ? " defer" : "") . "></script>\n";
}

/** Get a nonce="" attribute with CSP nonce */
function nonce(): string {
	return ' nonce="' . get_nonce() . '"';
}

/** Get an attribute registering a JS event handler
* @param string $event event name without "on"
* @param string $handler name of a JavaScript function defined by Adminer or by a plugin
* @param mixed $arg argument passed to the handler before the event object
* @return string HTML attribute including the leading space
*/
function on(string $event, string $handler, $arg = null): string {
	$args = array();
	foreach (array_slice(func_get_args(), 2) as $val) { // not ...$args - variadics are available since PHP 5.6
		$args[] = json_encode($val, JSON_UNESCAPED_UNICODE);
	}
	return " data-on$event='" . str_replace( // h() would escape " to &quot; but the value is printed in a single-quoted attribute so only ' matters
		array('&', '<', "'"),
		array('&amp;', '&lt;', '&#039;'),
		"$handler(" . implode(", ", $args) . ")"
	) . "'";
}

/** Get <input type="hidden">
* @param string|int $value
* @return string HTML
*/
function input_hidden(string $name, $value = ""): string {
	return "<input type='hidden' name='" . h($name) . "' value='" . h($value) . "'>\n";
}

/** Get CSRF <input type="hidden" name="token">
* @return string HTML
*/
function input_token(): string {
	return input_hidden("token", get_token());
}

/** Get a target="_blank" attribute */
function target_blank(): string {
	return ' target="_blank" rel="noreferrer noopener"';
}

/** Escape for HTML */
function h(?string $string): string {
	return str_replace( // this is 50× faster than htmlspecialchars()
		array('&', '<', '"', "'", "\0"),
		array('&amp;', '&lt;', '&quot;', '&#039;', '&#0;'),
		$string
	);
}

/** Convert \n to <br> */
function nl_br(string $string): string {
	return str_replace("\n", "<br>", $string); // nl2br() uses XHTML by default
}

/** Generate HTML checkbox
* @param string|int $value
* @param string $attrs additional attributes, e.g. an event handler from on()
* @param string $class class of the label, of the input if there's no label
*/
function checkbox(string $name, $value, ?bool $checked, string $label = "", string $attrs = "", string $class = "", string $labelled_by = ""): string {
	$return = "<input type='checkbox' name='" . h($name) . "' value='" . h($value) . "'"
		. ($checked ? " checked" : "")
		. ($label == "" && $class ? " class='$class'" : "")
		. ($labelled_by ? " aria-labelledby='$labelled_by'" : "")
		. $attrs
		. ">"
	;
	return ($label != "" ? "<label" . ($class ? " class='$class'" : "") . ">$return" . h($label) . "</label>" : $return);
}

/** Generate list of HTML options
* @param string[]|string[][] $options array of strings or arrays (creates optgroup)
* @param mixed $selected
* @param bool $use_keys always use array keys for value="", otherwise only string keys are used
*/
function optionlist($options, $selected = null, bool $use_keys = false): string {
	$return = "";
	foreach ($options as $k => $v) {
		$opts = array($k => $v);
		if (is_array($v)) {
			$return .= '<optgroup label="' . h($k) . '">';
			$opts = $v;
		}
		foreach ($opts as $key => $val) {
			$return .= '<option'
				. ($use_keys || is_string($key) ? ' value="' . h($key) . '"' : '')
				. ($selected !== null && ($use_keys || is_string($key) ? (string) $key : $val) === $selected ? ' selected' : '')
				. '>' . h($val)
			;
		}
		if (is_array($v)) {
			$return .= '</optgroup>';
		}
	}
	return $return;
}

/** Move system databases or schemas to an optgroup
* @param list<string> $names
* @return array<string|list<string>>
*/
function group_system(array $names, bool $schemas = false): array {
	$return = array();
	$system = array();
	foreach ($names as $name) {
		if ($schemas ? driver()->isSystem(DB, $name) : driver()->isSystem($name)) {
			$system[] = $name;
		} else {
			$return[] = $name;
		}
	}
	if ($system) {
		$return[lang(8, '')] = $system; // %s only distinguishes the key from 'System' in the login form
	}
	return $return;
}

/** Generate HTML <select>
* @param string[]|string[][] $options
*/
function html_select(string $name, array $options, ?string $value = "", string $attrs = "", string $labelled_by = ""): string {
	static $label = 0;
	$label_option = "";
	if (!$labelled_by && substr($options[""], 0, 1) == "(") {
		$label++;
		$labelled_by = "label-$label";
		$label_option = "<option value='' id='$labelled_by'>" . h($options[""]);
		unset($options[""]);
	}
	return "<select name='" . h($name) . "'"
		. ($labelled_by ? " aria-labelledby='$labelled_by'" : "")
		. "$attrs>" . $label_option . optionlist($options, $value) . "</select>"
	;
}

/** Generate HTML radio list
* @param string[] $options
*/
function html_radios(string $name, array $options, ?string $value = "", string $separator = ""): string {
	$return = "";
	foreach ($options as $key => $val) {
		$return .= "<label><input type='radio' name='" . h($name) . "' value='" . h($key) . "'" . ($key == $value ? " checked" : "") . ">" . h($val) . "</label>$separator";
	}
	return $return;
}

/** Get an attribute asking for confirmation before submit */
function confirm(string $message = ""): string {
	return on('click', 'confirmClick', $message ?: lang(9));
}

/** Print header for hidden fieldset (close by </div></fieldset>)
* @param bool $visible
*/
function print_fieldset(string $id, string $legend, $visible = false): void {
	echo "<fieldset><legend id='legend-$id'>";
	echo "<a href='#fieldset-$id' class='toggle'>$legend</a>";
	echo "</legend>";
	echo "<div id='fieldset-$id'" . ($visible ? "" : " class='hidden'") . ">\n";
}

/** Return class='active' if $bold is true */
function bold(bool $bold, string $class = ""): string {
	return ($bold ? " class='active $class'" : ($class ? " class='$class'" : ""));
}

/** Escape string for JavaScript apostrophes */
function js_escape(string $string): string {
	// the HTML parser doesn't understand JS escaping so < must not stay in the string at all,
	// otherwise <!-- would start the script data escaped state and the following </script> wouldn't end the element
	return str_replace("<", "\\x3C", addcslashes($string, "\r\n'\\"));
}

/** Escape string to use inside a JavaScript regular expression literal
*/
function js_escape_re(string $string): string {
	return addcslashes(preg_quote($string, "/"), "\r\n"); // preg_quote() escapes also < ! - so the HTML parser doesn't see <!-- or </script>
}

/** Get URL of a page in select
* @param int $page 0-based page number
* @uses $_GET["next"] cursor of the following page in drivers with support("cursor")
*/
function pagination_href(int $page): string {
	// the first page restarts the iteration so it doesn't use the cursor
	return remove_from_uri("page|next") . ($page ? "&page=$page" . ($_GET["next"] != "" ? "&next=" . url_escape($_GET["next"]) : "") : "");
}

/** Generate page number for pagination */
function pagination(int $page, ?int $current): string {
	return " " . ($page == $current
		? ($page ? "<b>" . ($page + 1) . "</b>" : $page + 1) // the first page is not highlighted
		: '<a href="' . h(pagination_href($page)) . '">' . ($page + 1) . "</a>"
	);
}

/** Print hidden fields
* @param mixed[] $process
* @param list<string> $ignore
*/
function hidden_fields(array $process, array $ignore = array(), string $prefix = ''): bool {
	$return = false;
	foreach ($process as $key => $val) {
		if (!in_array($key, $ignore)) {
			if (is_array($val)) {
				hidden_fields($val, array(), $key);
			} else {
				$return = true;
				echo input_hidden(($prefix ? $prefix . "[$key]" : $key), $val);
			}
		}
	}
	return $return;
}

/** Print hidden fields for GET forms */
function hidden_fields_get(): void {
	echo (sid() ? input_hidden(session_name(), session_id()) : '');
	echo ($_GET["ext"] ? input_hidden("ext", $_GET["ext"]) : "");
	echo (isset($_GET[DRIVER]) ? input_hidden(DRIVER, SERVER) : ""); // no parameter means the default driver at the default server
	echo input_hidden("username", $_GET["username"]);
}

/** Get an attribute displaying the progress of the file upload
* @param string $upload_progress set to the key which the form must send in a field named by session.upload_progress.name before the file field, "" if the progress is not available
*/
function on_upload_progress(&$upload_progress): string {
	$upload_progress = (ini_bool("session.upload_progress.enabled") && ini_get("session.upload_progress.name") ? rand_string() : "");
	// PHP stores the progress in a session named by php.ini so uploadProgress() creates its cookie
	return ($upload_progress ? on('submit', 'uploadProgress', ME . "upload=$upload_progress", SESSION_NAME . "=$upload_progress") : "");
}

/** Get <input type='file'>
* @param string $attrs attributes including the leading space
* @param string $rest HTML printed after the input, dropped together with it if the uploads are disabled
*/
function file_input(string $attrs, string $rest = ""): string {
	$max_file_uploads = "max_file_uploads";
	$max_file_uploads_value = ini_get($max_file_uploads);
	$max_size = "upload_max_filesize";
	$max_size_bytes = ini_bytes($max_size);
	// post_max_size is for all form fields together but the file is usually by far the biggest one
	$post_max_size = ini_bytes("post_max_size");
	if ($post_max_size && $post_max_size < $max_size_bytes) { // 0 means unlimited
		$max_size = "post_max_size";
		$max_size_bytes = $post_max_size;
	}
	$max_size_value = ini_get($max_size);
	return (ini_bool("file_uploads")
		? "<input type='file'$attrs" . on(
			'change',
			'fileChange',
			(int) $max_file_uploads_value,
			lang(10, "$max_file_uploads = $max_file_uploads_value"),
			$max_size_bytes,
			lang(10, "$max_size = $max_size_value")
		) . ">$rest"
		: lang(11)
	);
}

/** Print enum or set input field
* @param 'radio'|'checkbox' $type
* @param Field $field
* @param string|string[]|false|null $value false means original value
*/
function enum_input(string $type, string $attrs, array $field, $value, string $empty = ""): string {
	preg_match_all("~" . driver()->enumLength . "~", $field["length"], $matches);
	$prefix = ($field["type"] == "enum" ? "val-" : "");
	$checked = (is_array($value) ? in_array("null", $value) : $value === null);
	$return = ($field["null"] && $prefix ? "<label><input type='$type'$attrs value='null'" . ($checked ? " checked" : "") . "><i>$empty</i></label>" : "");
	foreach ($matches[0] as $val) {
		$val = stripcslashes(idf_unescape($val));
		$checked = (is_array($value) ? in_array($prefix . $val, $value) : $value === $val);
		$return .= " <label><input type='$type'$attrs value='" . h($prefix . $val) . "'" . ($checked ? ' checked' : '') . '>' . h(adminer()->editVal($val, $field)) . '</label>';
	}
	return $return;
}

/** Print edit input field
* @param Field|RoutineField $field
* @param mixed $value
* @param string $labelled_by id of the element with the field name
*/
function input(array $field, $value, ?string $function, ?bool $autofocus = false, ?bool $update = false, string $labelled_by = ""): void {
	$name = h(bracket_escape($field["field"]));
	echo "<td class='function'>";
	$enums = driver()->enumLength($field);
	if ($enums) {
		$field["type"] = "enum";
		$field["length"] = $enums;
	}
	$options = ($field["type"] == "enum" || $field["type"] == "set"); // the value is an array of the selected options
	if (is_array($value) && !$function && !$options) {
		$function = "json";
	}
	$json = ($function == "json" || preg_match('~^jsonb?$~', $field["full_type"]));
	// don't re-format the string sent by the user, it would discard the invalid value when re-printing the form after an error
	if ($json && $value != '' && (JUSH != "pgsql" || $field["type"] != "json") && (is_array($value) || !$_POST["save"])) {
		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$value = (is_array($value) ? json_encode($value, $flags) : json_encode_exact(json_decode_exact($value), $flags)); // json_decode() would round e.g. big integers
	}
	$reset = ($update && is_identity_always($field));
	if ($reset && !$_POST["save"]) {
		$function = null;
	}
	// the form from Select can affect more rows so it must be possible to keep the original value of each of them
	$functions = (isset($_GET["select"]) || $reset ? array("orig" => lang(12)) : array()) + adminer()->editFunctions($field);
	$attrs = " name='fields[$name]" . ($options ? "[]" : "") . "'" . ($autofocus ? " autofocus" : "");
	$labelled = ($labelled_by ? " aria-labelledby='$labelled_by'" : "");
	if (!$options) { // the options of enum and set are labelled by their values
		$attrs .= $labelled;
	}
	echo driver()->unconvertFunction($field) . " ";
	$table = $_GET["edit"] ?: $_GET["select"]; // $_GET["edit"] is not set when re-printing the form after a failed save from Select
	if ($field["type"] == "enum") {
		echo h($functions[""]) . "<td>" . adminer()->editInput($table, $field, $attrs, $value);
	} else {
		$has_function = (in_array($function, $functions) || isset($functions[$function]));
		// skip 'original'
		$first = 0;
		foreach ($functions as $key => $val) {
			if ($key === "" || !$val) {
				break;
			}
			$first++;
		}
		echo (count($functions) > 1
			? "<select name='function[$name]'$labelled" . on('change', 'functionChange') . on_help_value('^SQL$') . ">"
				. optionlist($functions, $function === null || $has_function ? $function : "") . "</select>"
			: h(reset($functions))
		) . "<td" . ($first && count($functions) > 1 ? on('input', 'skipOriginal', $first) : "") . ">";
		$input = adminer()->editInput($table, $field, $attrs, $value); // usage in call is without a table
		if ($input != "") {
			echo $input;
		} elseif (preg_match('~bool~', $field["type"])) {
			echo "<input type='hidden'$attrs value='0'>"
				. "<input type='checkbox'" . (preg_match('~^(1|t|true|y|yes|on)$~i', $value) ? " checked" : "") . "$attrs value='1'>";
		} elseif ($field["type"] == "set") {
			echo enum_input("checkbox", $attrs, $field, (is_string($value) ? explode(",", $value) : $value));
		} elseif (is_blob($field) && ini_bool("file_uploads")) {
			echo "<input type='file' name='fields-$name'$labelled>";
		} elseif ($json) {
			echo "<textarea$attrs cols='50' rows='12' class='jush-json'>\n" . h($value) . '</textarea>'; // \n to preserve the leading newline
		} elseif (($text = preg_match('~text|lob|memo~i', $field["type"])) || preg_match("~\n~", $value)) {
			if ($text && JUSH != "sqlite") {
				$attrs .= " cols='50' rows='12'";
			} else {
				$rows = min(12, substr_count($value, "\n") + 1);
				$attrs .= " cols='30' rows='$rows'";
			}
			echo "<textarea$attrs>\n" . h($value) . '</textarea>'; // \n to preserve the leading newline
		} else {
			$types = driver()->types();
			$type_length = $types[$field["type"]];
			$array = preg_match('~\[]~', $field["full_type"]);
			if ($array) {
				$maxlength = 0; // an array value is not limited by the length of its elements
			} elseif (preg_match('~date|time|year~', $field["type"])) {
				// the length of a temporal type is the number of fractional seconds digits, not of characters
				$precision = ($field["length"] == "" && JUSH == "pgsql" ? 6 : $field["length"]); // PostgreSQL stores microseconds by default
				$fraction = (preg_match('~time~', $field["type"]) && preg_match('~^[1-9]\d*$~', $precision) ? $precision + 1 : 0); // 1 - decimal point
				$maxlength = ($type_length ? $type_length + $fraction : 0);
			} elseif (!preg_match('~int|vector~', $field["type"]) && preg_match('~^(\d+)(,(\d+))?$~', $field["length"], $match)) { // int(3) and vector(3) don't limit the length of the value
				$maxlength = (preg_match("~binary~", $field["type"]) ? 2 : 1) * $match[1] + ($match[3] ? 1 : 0) + ($match[2] && !$field["unsigned"] ? 1 : 0);
			} else {
				$maxlength = ($type_length ? $type_length + ($field["unsigned"] ? 0 : 1) : 0); // 1 - minus sign
			}
			// type='date' and type='time' display localized value which may be confusing, type='datetime' uses 'T' as date and time separator
			echo "<input"
				. ((!$has_function || $function === "") && preg_match('~^' . int_type() . '$~', $field["type"]) && !$array ? " type='number'" : "")
				. " value='" . h($value) . "'" . ($maxlength ? " data-maxlength='$maxlength'" : "")
				. (preg_match('~char|binary~', $field["type"]) && $maxlength > 20 ? " size='" . ($maxlength > 99 ? 60 : 40) . "'" : "")
				. "$attrs>"
			;
		}
		echo adminer()->editHint($table, $field, $value);
		echo (count($functions) > 1 ? script("fire(qs('select', qsl('td').previousSibling), 'change');", "") : ""); // apply the initially selected function (e.g. hide the input for now())
	}
}

/** Process edit input field
* @param Field|RoutineField $field
* @return mixed false to leave the original value
*/
function process_input(array $field) {
	$idf = bracket_escape($field["field"]);
	$function = idx($_POST["function"], $idf);
	if ($function == "orig") {
		return (preg_match('~^CURRENT_TIMESTAMP~i', $field["on_update"]) ? idf_escape($field["field"]) : false);
	}
	if ($function == "NULL") {
		return "NULL";
	}
	if (is_blob($field) && ini_bool("file_uploads")) {
		$file = get_file("fields-$idf");
		if (!is_string($file)) {
			return false; //! report errors
		}
		return (JUSH == "sql" // hexadecimal would halve the size allowed by max_allowed_packet
			? "_binary" . q($file) //! mysqli_stmt_send_long_data() to send more big files at once
			: driver()->quoteBinary($file)
		);
	}
	$value = idx($_POST["fields"], $idf);
	if ($value === null) {
		if (!isset($_FILES["fields"]["name"][$idf])) {
			return false;
		}
		$value = ""; // <input type="file"> from a plugin's editInput()
	}
	if ($field["type"] == "enum" || driver()->enumLength($field)) {
		$value = idx($value, 0);
		if ($value == "orig" || !$value) {
			return false;
		}
		if ($value == "null") {
			return "NULL";
		}
		$value = substr($value, 4); // 4 - strlen("val-")
	}
	if ($field["auto_increment"] && $value == "") {
		return null;
	}
	if ($field["type"] == "set") {
		$value = implode(",", (array) $value);
	}
	if ($function == "json") {
		$value = json_decode($value); // not an associative array, {} would become []
		if (!is_array($value) && !is_object($value)) {
			return false; //! report errors
		}
		return $value;
	}
	return adminer()->processInput($field, $value, $function);
}

/** Get the box searching tables, schemas and databases by name, opened by Ctrl+K
* @return string HTML
*/
function jump_input(): string {
	$labels = array(
		'select' => lang(13),
		'insert' => lang(14),
		'search' => (support("table") ? lang(15) : ''),
		'schema' => lang(16),
		'database' => lang(17),
	);
	$return = "<span id='jump'><input type='search' form='jump-form' name='filter' value='" . h($_GET["filter"]) . "'"
		. " placeholder='" . lang(18) . "' aria-label='" . lang(18) . "' autocomplete='off' autocapitalize='off'"
		. " role='combobox' aria-expanded='false' aria-autocomplete='list' aria-controls='jump-list'"
		. on('input', 'jumpInput') . on('keydown', 'jumpKeydown')
	;
	foreach ($labels as $key => $val) {
		$return .= ($val != "" ? " data-$key='" . h($val) . "'" : "");
	}
	return "$return><input type='submit' form='jump-form' value='" . lang(18) . "' class='hidden'></span> ";
}

/** Print results of search in all tables
* @uses $_POST["tables"]
*/
function search_tables(string $query, string $op = ""): void {
	$_GET["where"] = array(array("op" => $op, "val" => $query)); // discard the conditions from the URL, they could contain the SQL operator
	$sep = "<ul>\n";
	foreach (table_status('', true) as $table => $table_status) {
		$name = adminer()->tableName($table_status);
		if (isset($table_status["Engine"]) && $name != "" && (!$_POST["tables"] || in_array($table, $_POST["tables"]))) {
			$result = connection()->query("SELECT" . limit("1 FROM " . table($table), " WHERE " . implode(" AND ", adminer()->selectSearchProcess(fields($table), array(), $table_status)), 1));
			if (!$result || $result->fetch_row()) {
				$print = "<a href='" . h(ME . "select=" . url_escape($table)
					. "&where[0][op]=" . url_escape($_GET["where"][0]["op"])
					. "&where[0][val]=" . url_escape($_GET["where"][0]["val"])) . "'>$name</a>";
				echo "$sep<li>" . ($result ? $print : "<p class='error'>$print: " . adminer()->error()) . "\n";
				$sep = "";
			}
		}
	}
	echo ($sep ? "<p class='message'>" . lang(19) : "</ul>") . "\n";
}

/** Get attributes to display help on mouse over
* @param string $text SQL command
* @param int $side 0 top, 1 left
* @return string HTML attributes including the leading space
*/
function on_help(string $text, int $side = 0): string {
	return on('mouseover', 'helpMouseover', $text, $side) . on('mouseout', 'helpMouseout');
}

/** Get attributes to display help with the hovered value on mouse over
* @param string $regexp regular expression transforming the value, empty to display the value itself
* @param string $replacement can use $& and $1
* @return string HTML attributes including the leading space
*/
function on_help_value(string $regexp = "", string $replacement = ""): string {
	return on('mouseover', 'helpValueMouseover', $regexp, $replacement) . on('mouseout', 'helpMouseout');
}

/** Print edit data form
* @param Field[] $fields
* @param mixed $row
* @param string $query query which got the row
* @param string $time output of format_time()
*/
function edit_form(string $table, array $fields, $row, ?bool $update, string $error = '', string $query = '', string $time = ''): void {
	$table_name = adminer()->tableName(table_status1($table, true));
	page_header(
		($update ? lang(20) : lang(21)),
		$error,
		array("select" => array($table, $table_name)),
		$table_name
	);
	adminer()->editRowPrint($table, $fields, $row, $update, $query, $time);
	if ($row === false) {
		echo "<p class='error'>" . lang(22) . "\n";
		return;
	}
	echo "<form method='post' enctype='multipart/form-data' id='form'>\n";
	$editable = false;
	// the WHERE condition in the URL is not updated after saving so changing these values would break Save and continue editing
	$where_columns = ($update && !isset($_GET["select"]) ? where_columns($fields) : array());
	$continue_edit = (count($where_columns) != count($fields)); // without a unique key the condition uses all columns so the button would be always disabled
	if (!$continue_edit) {
		$where_columns = array();
	}
	if (!$fields) {
		echo "<p class='error'>" . lang(23) . "\n";
	} else {
		echo "<table class='layout nowrap'" . on('keydown', 'editingKeydown') . ">\n";
		$autofocus = !$_POST;
		$i = 0;
		foreach ($fields as $name => $field) {
			$label = "label-field-" . ($i++);
			echo "<tr" . ($where_columns[$name] ? on('change', 'whereChange') : "") . "><th id='$label'>" . adminer()->fieldName($field);
			$default = idx($_GET["set"], bracket_escape($name));
			if ($default === null) {
				$default = $field["default"];
				if ($field["type"] == "bit" && preg_match("~^b'([01]*)'\$~", $default, $regs)) {
					$default = $regs[1];
				}
				if (JUSH == "sql" && preg_match('~binary~', $field["type"])) {
					$default = bin2hex($default); // same as UNHEX
				}
			}
			// $row is null in Insert and in the form from Select if it affects other than exactly one row, false then keeps the original value of each of them
			$value = ($row !== null
				? ($field["type"] == "set" && is_array($row[$name]) // enum keeps the array, its values are prefixed by "val-"
					? implode(",", $row[$name])
					: (is_bool($row[$name]) ? +$row[$name] : $row[$name])
				)
				: (!$update && $field["auto_increment"]
					? ""
					: (isset($_GET["select"]) ? false : $default)
				)
			);
			if (!$_POST["save"] && is_string($value)) {
				$value = adminer()->editVal($value, $field);
			}
			if (($update && !isset($field["privileges"]["update"])) || $field["generated"]) {
				echo "<td class='function'><td>" . ($row === null && $field["generated"] && is_string($value) // Insert displays the generating expression
					? "<code class='sql jush-" . JUSH . "'>" . h($value) . "</code>"
					: select_value($value, '', $field, null)
				);
			} else {
				$editable = true;
				$function = ($_POST["save"]
					? idx($_POST["function"], bracket_escape($name), "")
					: ($update && preg_match('~^CURRENT_TIMESTAMP~i', $field["on_update"])
						? "now"
						: ($value === false ? null : ($value !== null ? '' : 'NULL'))
					)
				);
				if (!$_POST && !$update && $value == $field["default"] && ($field["default_sql"] || preg_match('~^[\w.]+\(~', $value))) {
					$function = "SQL";
				}
				if (preg_match("~time~", $field["type"]) && preg_match('~^CURRENT_TIMESTAMP~i', $value)) {
					$value = "";
					$function = (in_array("now", adminer()->editFunctions($field)) ? "now" : "current_timestamp"); // Oracle and Firebird have no now()
				}
				if (preg_match("~date~", $field["type"]) && preg_match('~^CURRENT_DATE~i', $value)) {
					$value = "";
					$function = (in_array("now", adminer()->editFunctions($field)) ? "now" : "current_date");
				}
				if ($field["type"] == "uuid" && $value == "uuid()") {
					$value = "";
					$function = "uuid";
				}
				if ($autofocus !== false) {
					$autofocus = ($field["auto_increment"] || $function == "now" || $function == "uuid" ? null : true); // null - don't autofocus this input but check the next one
				}
				input($field, $value, $function, $autofocus, $update, $label);
				if ($autofocus) {
					$autofocus = false;
				}
			}
		}
		if (driver()->primary != "" && !fields($table)) {
			echo "<tr>"
				. "<th><input name='field_keys[]'" . on('input', 'fieldChange') . ">"
				. "<td class='function'>" . html_select("field_funs[]", adminer()->editFunctions(array("null" => isset($_GET["select"]))))
				. "<td><input name='field_vals[]'>"
			;
		}
		echo "</table>\n";
	}
	echo "<p>\n";
	if ($editable) {
		echo "<input type='submit' value='" . lang(24) . "'>\n";
		if (!isset($_GET["select"]) && $continue_edit) {
			// the printed values were not saved so they can differ from the WHERE condition in the URL and no change event fires for them
			$disabled = ($where_columns && ($error != "" || adminer()->error != "") ? " disabled" : "");
			echo "<input type='submit' name='insert' value='" . ($update
				? lang(25)
				: lang(26)
			) . "' title='Ctrl+Shift+Enter'$disabled" . ($update ? on('click', 'ajaxForm', lang(27)) : "") . ">\n";
		}
	}
	echo ($update ? "<input type='submit' name='delete' value='" . lang(28) . "'" . confirm() . ">\n" : "");
	if (isset($_GET["select"])) {
		hidden_fields(array("check" => (array) $_POST["check"], "clone" => $_POST["clone"], "all" => $_POST["all"]));
	}
	echo input_hidden("referer", (isset($_POST["referer"]) ? $_POST["referer"] : $_SERVER["HTTP_REFERER"]));
	echo input_hidden("save", 1);
	echo input_token();
	echo "</form>\n";
}

/** Create repeat pattern for preg */
function repeat_pattern(string $pattern, int $length): string {
	// fix for Compilation failed: number too big in {} quantifier
	return str_repeat("$pattern{0,65535}", $length / 65535) . "$pattern{0," . ($length % 65535) . "}"; // can create {0,0} which is OK
}

/** Shorten UTF-8 string
* @param list<string> $patterns regular expressions to highlight in the shortened string
* @return string escaped string with appended ...
*/
function shorten_utf8(string $string, int $length = 80, string $suffix = "", array $patterns = array()): string {
	if (!preg_match("(^(" . repeat_pattern("[\t\r\n -\x{10FFFF}]", $length) . ")($)?)u", $string, $match)) { // ~s causes trash in $match[2] under some PHP versions, (.|\n) is slow
		preg_match("(^(" . repeat_pattern("[\t\r\n -~]", $length) . ")($)?)", $string, $match);
	}
	$length = strlen(isset($match[2]) ? $match[1] : preg_replace('~\n[^\n]*\z~', "\n", $match[1])); // in a multi-line text, the ellipsis stands for the whole last line
	return highlight_matches($string, $patterns, $length) . $suffix . (isset($match[2]) ? "" : "<i>…</i>");
}

/** Escape HTML and wrap the parts matching any of the regular expressions in <mark>
* @param list<string> $patterns regular expressions without delimiters, e.g. (?i:abc)
* @param ?int $length print only this many bytes, the matches crossing the end are highlighted up to it
*/
function highlight_matches(string $string, array $patterns, ?int $length = null): string {
	if ($length === null) {
		$length = strlen($string);
	}
	$return = "";
	$pos = 0;
	// (?| - the groups of each regular expression are numbered from 1 for its back-references; @ - the regular expression typed by the user can be invalid
	if ($patterns && @preg_match_all("((?|" . implode("|", $patterns) . "))su", $string, $matches, PREG_OFFSET_CAPTURE)) { //! highlights only the first overlapping pattern
		foreach ($matches[0] as $match) {
			list($text, $start) = $match;
			if ($text != "" && $start < $length) { // an empty match, e.g. of a*, is skipped
				$end = min($start + strlen($text), $length);
				$return .= h(substr($string, $pos, $start - $pos)) . "<mark>" . h(substr($string, $start, $end - $start)) . "</mark>";
				$pos = $end;
			}
		}
	}
	return $return . h(substr($string, $pos, $length - $pos));
}

/** Get button with icon */
function icon(string $icon, string $name, string $html, string $title, string $attrs = ""): string {
	// tabindex - a drag handle can't be used by keyboard so it would be just a dead stop in every row
	return "<button " . ($name ? "type='submit' name='$name'" : "draggable='true' tabindex='-1'")
		. " title='" . h($title) . "' class='icon icon-$icon" . ($name ? "" : " jsonly") . "'$attrs><span>$html</span></button>"
	;
}

/** Get link copying the adjacent <code> to clipboard */
function copy_icon(): string {
	$copy = lang(29);
	return "<a href='' class='jsonly icon-copy' title='$copy'><span>$copy</span></a>"; // not icon() - a submit button would send the surrounding form
}


// used only in compiled file
if (isset($_GET["file"])) {
	?>
<?php
// the version in the URL contains a checksum of the files
if ($_SERVER["HTTP_IF_MODIFIED_SINCE"]) {
	header("HTTP/1.1 304 Not Modified");
	exit;
}
header("Expires: " . gmdate("D, d M Y H:i:s", time() + 365*24*60*60) . " GMT");
header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
header("Cache-Control: immutable");

ini_set("zlib.output_compression", '1');

if ($_GET["file"] == "default.css") {
	header("Content-Type: text/css; charset=utf-8");
	echo decompress_string('"c0B/i%.!2P^$+J;q?;lSat0}.}UR?pQRQ=I/<Mh/1E7ZVIdpd4#@sMA>y~s2#&Oy-BM<&wG2W"=MMBq)@cu:%4G.KyFjV)c.rwkN3^dq=yQDYiS_gw*
`du6RIPRS$nXE/0:`"Zcw$vZwmkuS@lj0x:}M1o]lkQ}n9)3Ah_,]by00V+?3@k1#IpFvqH|BM#XH|ml3
_z]$U}0.thA[f60=7R_jIRt"&
m[!p+Ywe&vw6lJ&E5vbxr3`uF2KU17]fV>=yj~lb%Z+f.4;siTtq$f4!UsP`mmF0]w]80ZT1FN+p@E7hG/!m>yT(%=NQV_LY&/&:tb<Jy}E~)nKGChyW)Yrv@yEa5A),F#c..g&pKML,2~kB-#R.ij.4r&>q$~FnX:""3?mPSQBPQemo-1gwD`@=3CU58jYB0S`,+utR)eIIA}B:Zd0Uo^_%f/mWt_WTKa6qB+tx9QhgIaVJ%rYUwjJJ
lv)FJ4ob%]-S"hm_CU}$W.Ag|#u6r??A:>hk/kg@R0Gw}
3u?n)QCNu=%krKo=.+>S]E-e-rLwfb.j(R"aKh65_ka2)V,d[uM4[;?pm6+Owbns(<U*kKR?jBh>bSrPAo[HZb6&:`t;}epT).[
akWb9fW-:q+$H._&o3wD5F^>!vMF0JSvCYKVeeXFXsXp.6a82[p#_oO*!ixZ1-9AUE,j}DWxU2Oj#82y
c6N}J-EArRkg%FIF-!c(_OnfO
vW%76F]jtlecO%m1=eOt41i;[GVbj
5t_riMf.fPT<Hy5aUXmr3I&l=H-9@}^1g/Qims(`shRzs=q)4V*F(%P=p9/3_t;j<?/<g?09:W9SF.kt9NYVpir~WDW&ylHF)TGYy
1jZx2gwdkfF:pV&ZJa(adnnLL4ttmc!l6A5o)=.}J"SMK)iW@B;-Ca,J_yGDgj*(5NbfC7[jVVOpbi7s0g5aOf4J1@Hce&`7D/]crC$Pre>dKd1eN9afq!k;;`>&t%+OET%7f>!iu1g>t;(0D{G4r|7u>5(=,#@?O]SR?>Ffm?exC#jp$:K%RDNG
DuHtIa*1.5("tNzi)$~#aX@.ake(1$J>{idJ`TpGjfcmQ>6y4K|e_&=T~_z=&X*I*,;
7rI:T+o!5U>YmS55O0`/p/Bhh]CWycTwn]S7Fbfve!"gS7$s0iZjn
,i_q1vubk;B5~dWY3dO00ZT#s%+BEM<ZAke3l
(amHw(TO*"?hJ7gJbbrur,<R>V"_jv?O(R._>-&PN2~C|CV?l-{Jf@cwmCZ4B-c%7

+ar&wX%hQu6Seun8S3h+(~
)&cu[31-p/hTu94gOqLsQS#AiJR6n6pAXfB.n_[1:yC:,`y*Q[t!?F4Fw*.=SHo%lHw_:GX_YWv4+c|$;)^>1Wg<yQ;yM>sG}[]i@KbrNlH$~!#<BOX&4QvBB#3Q?O&;m^Jj-TR2FU4!2.~oEgy6dh?+4S8-P!OhA#qRB8U8g`AP%MS")%ZD$M"@rvou~08&O5Wm-w`^nW/`K;7IAaWoAj*MKKgrG$lkt*[#T5T2r_M2`p:v3^)o#N!.6SHgWCbT#rPl%9~F{8_WM>HBIRaV:&o,/:+6P>#iLYLPu)7)oPO`o4$Ovsl3Hb:>cB#i0NTa|!->2r[y
&?+wE#U*h"2F[>b@i2
y9+V}s,JJ
Z"Zy_G3f-90f5h!$:8M+~@d#6g&<<$Kc<?>gNw)Shb;eJg>t&:[!v-vpES)8mb,vOx|<>4``9C5Ly]{]F)sV:s#iKyIqL3D:QY&py=!LSC]M}8
&5Su
^bP^a!(H*dV(#D;&>Fp^g+5HzaG]uA`7Q:^!,Tx=~&4tu=TJk1+K1ix%(l:ru86J79PZ]=Xc7@$35IiC2fz!B5qrv&#kREO$:dF)IK|55?4W.J}6_3CP<GbA2"ZdZrS`
cI)3:]/z2;IK;k$"Y

Jy8<{EK_d"`1[i@/rZq/60GcXSVe;L
S5f*+Jr{=vBpdT%I_yj<Eo+/i4o6Z+#Cb^8W^$Dz3*N_U,a<69S
8p38rVXD*kh7.X[RXFvl];^OOa5J%X3U]-RCpv],drw4K?3Pa@`*Pr?gry<<@$Y-7H%@G@*O#>
cjVnzv7kHs]%O]#-_r2TcxvkTk>Kia9Zm9[c(i1up0&W)
w:{DVk_xpSd4IY_oPMn,Cj`i2
bI_LX?nR3
>"q2oq#27lQ0x6Ds:uuM64wN{a1
)w[$JorD[YtU>ZPZn0ToMkfJMR!N6v:mU[y9Q-d]5424fW??kBH-i"RK:ty"naTfhC9rU:^pJlFm3$LZ:aF(y;s@lg&=[P>a
Ce8--{men&TJYBs)2:HqW%L&rpqC^<FMr&M!]P,J-}LZ&RbhO=jV(70F&BpE^gCKdQ.|+8C]T^d{@o#ckJ,t::?=D<rTw>gRr&X!"fZxc{36(|b(_<xfEa8qc[bRsS3x
(7#QPS1C-uRVKV1b]tC0IyupqD2jy>VRq<ZK~sX.
^L#<rb&r2Y_PS:opMow[8kQ6WysU7,4_9>6`*PRsy2]JE-n%%A-l!wI2P?x#qwFW%mUu/+?"
yn1]$c3Fcra40kKp-Uw1H+E>M#b=g5#QuGZ3el
HuD4[i
}cPZF4U_`8_T?=7)55%]rC0F"r3="6>48R{I$0Dmr8PXkEh^*klrhfZbpp9rdn:my"4-^?HIz(8,Y8Vjm0@[]KTgmM^3FasYyr3QV-&O.FAVQ9AE?aV:`5P)^m>`N4SLLZ/<!qU==N[t;x!n&ml!/<aT(N=@i>*NOSxL#4|^Y+Aus^*1[JL>fB^U#Xz-vO/NA-7?):FyQN2ylHZg)T#x|b:`mw;#O&Gy{:(Oq!QOT[k%hf_puaL=l$;ZBVt%C>&dXD#roKv+sXX>odF)$xMOij-:m>bMhZCbe?`5B]$sZZpw#mL/Uc(JA1k
#6jj,lEvSdr$]TMPJ)m(rI]G(lP,Br&,`1GPC*[>`&r<TQeT(l|O/9O@j2)a@IpKBq*,_hr+4H#oXtcHRa^]2D&Zxv3?|h_UYt!ioc0JOAZV4M"^AlCQqvJilz(@[^RMY^?n}yFIu;KflEJn]tGCcn
6p<^U`/d:gyBkrXywd2*Lg4Gp+nqw@M]y:V3>tiDKa`.JsJhwfptD_TvW`(C,GReKYye^pvXi5W7,ex^yNlPkspet3crytrMwB^LxOF10JdCy^iZwGNAoV#pH55%rMe%%r+BxEx|cgx_3:z#[l3+@;K<usw_78nf<lPHBAFz?vrkBHU:ThTms@24CxZkgCRpwOb!.8LGK3+.N2_tJhy.QM`aeyl,kx*r6)c6J;Yt="U6f9L#X;bIWpde@t!NXWlqL@MKG~Kva+w>689Zu]H8vZX3C|__D$+L,E["u#,ScmU%h9e#(+%3E[^wc,bnU`+yo[DoA:WEFejsyM^e7N`KyzW2tT`g$]IBdgaQdm+YA&`U
z[8U-_WBXw2(?L>Yk3=u`3c>$LEctKA<xm`#`d&ysZTZ+Xd]3CtIfv8rDs<3aJU$7WZ5mG@ip7]Xb-LuN3LWu71:G7T*x)IaakxTs4_S2#nZNQFEF4YuF)5HPr4K2L4bwf=h+1,v|1tf-ekl0)58#w<MRt!;@*3qxTvw>yk^Tt!jGSi?kl[5HxMB"*R7:[{a8b7-(B
v+O2%#N<JP3G?u-JFb"(kKLEk."uoKQ7Ya.h,NW+U6)L0VSOJ-"1-|+FMI+w)o[`7SX@-gSN/Y$!So8M@Pd9q;(-y)rRSe^Xmf2jFRS/j-qIV"m#_8W3v4cyJ#+@s9KIa:Hd3FB<_xR"4>lGadI:s~Jie7v~$a?s-O
HHH3?8ZDQdBi3L)p-z#8o&YC/*~*<1%4<x9/tyu"Bz$<qf+S
(
HcreXA4JctvTnF3x_#%Na:YM:^>9@XXziAFI6[o
31$W>}P@K_uYK"$Iqg+$/DN`A`bzou?T64:i6Tk620*U)vrykZgABN6}W<:n]|qwHf-N9/eN^xL;"gm!Qsw4rK
{;&_UCoZnR(<OPuV[H=LY%!
^Ko!pjs<Jn4j!(q>;B]wkJWuW`G_x:4V2S9^jF`xhU?h9C59Lh%UE.=/|dX5aKGsiW?BW?#%@?7y}6*D/f,uZ&m');
} elseif ($_GET["file"] == "dark.css") {
	header("Content-Type: text/css; charset=utf-8");
	echo decompress_string('"OsX*6/V>fj0U7wCmN6"e&&W%oaU8Rwigb%
ew<W<=;d^V!&RwR(370^#bNIuHJo>Gt*SeT;xq..*->-M.&0A2%9i?R-X$*A1(x6mU!XFNBhA)N+&vG[i>M"0#Z.0@~Eb?SXy#Lb
wXK{TL4D%dJhIMJu`]M/#4WAL/`z5b@]v>-"`J#:XY)9t}0d>F?uZ#bPd,OSt5
j=
s":IkFeC<D[wRKE9*&`(u@iQh-#$0I`weW#F;UuPQM6^j"P65T][3iU[*hPK!"e{`|>Z44FcT)awF]Db&cF)v7Z:bh+JmL)?pQO[C{v},7D8NT.kY8]P<O3.gvq^$[^FFq>t2U&1oU9fE&7TsYe5N}2X^%Old"d+vmj!Yf6;M@VjmNYDv[l`4%nN]fPXI}p;fVZB^
&
x:sm6)_q2K23,,4["=>[`+[J],d=eW;BtvOXw#R}-Sy%.+OK3MBv<!:1cK,"oVj??P@@:Qfr>f<tFa3Ki?I!jpypA+$&LsPx@VSQ-s.hT=+u(Ie@[uU]0t04(1O}^=0hBgHy+XA5[)p-uM;gKDdf`QgeY8r9He:fqJ_`FyrfWAfiSLw{Q9D+*
(`%zj.6(j7<_W`L:NT,/h_Gi#,NqEhA!%RNa+Kod-bxre/oB3M].rorQ]ya3l6Ow::3wTAk@Pq3JZ`/E:S;9flS<eEW9X(G;9YwpAerU7x[.QKj&bIa3XfvMWRKtE(a,7_VKn]JLC]n<<w
IUAt#WNcR-qJV(odOjaW)EN$B7s85S9ae0(J^OzFFdZ<6<@>dluO0!Rd#R[YH:I6|ksVK-]BZ6WkC!SFIAa"G&Z69<Y.[&R_@914Rl?`8uiD_w*nT?I.ohZ`[');
} elseif ($_GET["file"] == "functions.js") {
	header("Content-Type: text/javascript; charset=utf-8");
	echo decompress_string('(kTbOh"G:>Gtk,h1ST9EkedZf[JK#g[?FTC)Qgcg9ozG(DRE4fnQ1QY#[8&SiS6)6/5AyU:i^v^ecXzA>3RK%bb;3;7L)wTZ~;vR3Ras*tFV,1$X$H)=FL"I.cssdcN53DBd8X@
cIzGc.xi(#[KkNiC#J4_pM
53w+
XV#tXa;
w*1cBxCmY]~eJi9r^/5b!Tg]mWM=_
DrgMDHBM9H#c72.gHKH-7yr:qD8(m3L"C;FBfG>pH*hv4v2<m+|V17Vp~2CTW:VMrB=C5`e7p[a+z>q_Ult@$g>$gk8/SlLrQl)0J^.]60u5+7{4"]Z&a7B2m(as*[.C;b;ctyNa~
rWMq*i4@GMQ6,sp1::#aKx:@VGB"KJ#/_]g;27PjtvhMS$aSJ?ckTY
d7kk^:@_bu)U@Psx4`!+5[5DH}jB
o>7Sf
M,`gtPnTw*OUhvnMDg-#I`o7tiVEr/a`lgr3x;#o-]&fqt~P$-@uKET-x$(FdeA%kGC66+4KAYUDz%5f<Om!sl9H[NGOfv[i]2+m]3fldc18`-:.}i>bs)a*49/xIQY)dGc-t_j5ipO2Iy,[f.GX!@<?PH(Swax"%cR@^dyp/.]?.EU/RH&^Kk#qNa|vWf/sbl[`b2(uP*gR$qe1~2~^Mc;#|<Se}PudSEvJvVH?MR/)>q]2T
?1sM4c%Cc6#Bu@Py
JIgy(gpb-=YCU/]~Y,mB?7#~YL8Ni-GK,@+LojC$>CWztbwMZJ5pe~OHF~Ljrm4V$;Q|@<xW.Zij]7N`5sskM1WA<3FInN%R"K!>LRkMF:$n$O#1>(t;Ms[80`SZ^a?J7AZluVuRM649K)0@&Z,p
=h"JMoh5|9gx`#xd|e<guR%l)Y~f}/E^;Z#G2o|]D)01e??m}p
0Yve!J+54;aAUmFy9buM8!M|>v2tZRu%#g[T[^JLg07,x"xzobN_a4wP$v<&TdO_e{4/.m@Ad*^J!Y=Wa=Ruo@X@i#ykQFV%`I1Xh*Db4KaAm`_kkDUOy:[rb$iO>yGn"LcvaFB1O@m9(!b{[9R,)yF(f1W6Og[bFA8*dJSyoP1(B#?8/-*X+%G(bz<
<z(p*qn}dOAIt~4!7Rmku@YVxV?~Rhr%Yi>g"4(y(vt[AnlkO9I_"_ctyv&!ajTL*+>7Q,/X
P&Y1tdN1"_l!=5tUY,}[{I_[3#qH
YJ+u0tWo6-n=^FH>h(;1xe(x&6YWo>@(ZC96"RGW`K/nY(j!7^Kv!D#k#.@(`E!RP#8oa?p<l=qi9:#R-]EFtH0EC%P_o,R2FkI(UFNpr7f*g&fbbawwQ=JQeBQWEzWhO<c|fM/ax07@y>/S+I6-`aOA(AUS=8AF;?E&,
s)CV6bu}.m1=Q.t]^45XF}f=/.FicjRU:aw.s/MQ]Ut-tSs+vYGocDAVcoBfm_yF5NR-v]L^YFu4hZ5$9w+E,`]RD:+`[cNC(j*N<1C(m!W!fy(p&wuv!L-f$E6]8!lCXe^`w0p<Qg&g>,vJCS<Wm_x8VGxUHc+=5**cw8T3I{c
^n3nG2R7RUD/H[kj2mY"fb,ivfb@#yM;LSmcgNnief!(CFR7
hu`)A)Ju:_aRk2B)B6i`4ez]JkI@>x%mKGSelqLgEL7
}P~j|F!U5gE&SmvRIi0d)8)#2JF,Efn(R<jj"+I>UZoM;]lsw_g:lH],g0(#dwsZ[/2P:?Pt-fi>|V;G2$h`2`]Q7F8".!eK_Ba-G:wBJ(0:i"99Y^#"eZD&rlVOIT:LaqJPyh@&>89.&$LGFvj]^$22w=SlPB-iuypnREoO!/7nrLx%qvL.bL`gWng#~ms1TP./?_(]UZ;djNu,/`Mysq~">+Dudklff
YA)uYu%?SeBmpcx
U@Gz&#S#@v#$Ht1v;=uty,x=ZeAM{+
-,4(pDL{[$ZV9Vgw&aN@"$:{=@T8Ius;NTQq.@B^ENNHryg.I*8r+b"<h|3~hT)NL`-EaRW{/;lx;Z)kbIj&_=g.l]#ACE3=z!OwK}kk)MsqfG<baMxKRY(K)6e@qzkIV~+DrDdYCH8Ncq
w7#utDWuo;mc8]J=nb9cZCJJ|7E+^c3v$6YXpQl#E)=dIVD@4G1U}C4r*vEu[>K-2_+bi8X"0ORiDGY2L2Rsr`fNb4.4x[
=E?3In:KYzOep-Q"s8+J7D3!,INmRl)(CGDVAN=}f{LjadSjv91(2xJqd7Tk:::{m5??mutj4(hQ4qkLI~N
&3@vWVvJ^XBCj_D92E?UAP/r7GNNyh>g3/cH6!q>JJ2R<-&uV7*M2[u%979VR`_FTtOX8Ih)G"ka+E9(aAMLKk:z3La,!t*Xpmc^dLBfHqF
3s"[E]$Ws*:uNb;oqrtBpQ/?^m:dW+]j^6o<[
o0MeF21oONZ[2n2Jy,nvG!80L_&?/PpbLqsPKx6@p(?*4;_P>j:]B>uEXrV_h/d5C;[m8&I_2jG.7[[3Ngtlv-A~fVS1RfO+#fP,JXhoiy1_Hb:K/+MKnN(<drqC-b-0i<GH1WaAa;3XPk<(S;X=bQE|)|Eh&j8f2-qSBzK?JzRxm{wtB#nE
i&65o71Lq&go<8kPy!nN0HT5
%3iF)#Y6H."K!cN!Sbdd5c1uZ/XD#OdC1{<*uVL`fmy78WX5tz8aap
me#VMvyg67`pGejsHZQp[f^#o<U"kRs6EegvOHaU~uK]A?byqr`1]T9)T3c:H9DeJ7}q&>o?.vgo0+plI)2:EWlM":o=y$a.oq$E#0},OwC_ruO#q*dqn)=1%nJ/v_KD[fn"RxLC@%_Tj+a4X$E!M
`"&Z|(VbDK??=/qQ]d`Z-x28p#T&BcmN;4|*B8USrBn8
jd8X:c];a3.eCZ-U#[/Q,3j#7EVZo{!jA_PtyKVot$yJ<r^;L2Z[qCykj^2ff2J85uAHSDb
"ztutX#z`4)/d
]Sv
Y7/Tu$rAe
BJmZ0x5rN00JPzfgtrS1jvwN=1q}Z>yv:Usl,ccD&UjdW
bc4{1EM
6l@[U9cTt=Qeg2#m>>$H:57b%DZvaGv@q4.[(xvlNjJj;1`;XJak:m>kC2Ka8}v~%4^Ns?O!F>;>w
Lc`5R
SXXR,H%,aaV`Fc385dYlo.oK?/)Nl}6eX.QPogyMi@s=S&x0cGK?-`l49jK>MG$Q=O8}381h!(uAm]C8fVoZNfBQ#-%>I8tE<__<eh.A`1%.
^j7V_/cMo1NE#,TgGN[*c=`b2j4"ZqqnIg$ie=GK/JR#x[id;=FLv&-909xi]LaY)DlWj!?*~LZ.SLA!=8mQF/nxT>|C]Q6v/7.(6aCR0<b6Nu+AFLt]9kU4O(FUB7P@?1zu_5ITYDnBjPZP1P#Q_9G^nw&HW`8
q8t6UNks]+eT{3}[a1w:n=o?k]Ip92kU>L26!9T%>BY;L"b(BNOR=dn:^,%*ZK}/FC:.$C3t[Y|T,.>X*ev`J4|FWVO/Dm@04Ds"Il6WT9LSl?r,:[6J/o4C6&?:!^OTB`w(mosVZG3)Y]YYp`uT+2Jr66h"ki77]OeflguP4UjJ^te:iYH6X5S5JPY6%"#JJNbK[#U0+rJ!pJ2q73v-*ZHFE86MA<t4HNsII$3K=8|-O7JxiTBE[jF[20L.Jpa*1"5<Kvu?L8I`bS6d.d5xJ4E)xCs-cN,Z3#qtfG1P<s_>Qrq2bHcbmGAmO+n#6H<SbyEQG6&pP0._i=Kkc>$eE<c_}xIh?$=U(aC"_`opt?#(9HsxzE=QN#-+O!Ma*-WD%_U7OrC*Kb2!j)sQSyY?ao$SlZ9NybCg+.{Y4l<Z"#%Xid#<%,/)m:J8r`w$S?0N(ATUt;c1}P:`x<+
9,74[N12.."MO1b#T.Hg]l.3#@tfY[}H{ocdD[zAE+wB}]QEMt-tvGE)Hal#MJIl;Ls:-EI.)CAg8I)9?ipDqE?Y#b;9ru%5<vw<Ku;:3)7YIF+ECM%z$_`RiTp*)M<dxVq_MT~s;EY<q@S:o<[:?t7)PbrP$SKIsq=PGWRqx*$Y2&N@ymb[)BDyIC`W`I<QMK.Hk0&ye62`jr%7FB5*WUa6kvo2#?q":,12;3E%N$9q;PiX^Fn%7Nth1_fYDCRipPRN.t|FX:ee.:&qT!:(]=HZRB>P}F=:D@L;<ZEDY2gP2&QNT_m#?qT)=P:y=+?T+Zb1o;44;Z:0|$ND}GL3?BQGy6XRWL=T_FI"HEd,bSV%@h=C_mIT#TLNc!Jgwv;a+32.Vkv[*J6P
!o7$UaqWg0Omf&9y#(=n8u5D,`$P5]J4#XRt$
#Hp}0_g^"I>fiY0vThoY!oEm1dSBdGceQcOn<v)dtkmDlAP^M=AI%V:MG4Zs`w>IC+e8ah@p(j@qI[7c2hWoasQ`]FHE+o/iWAY|W,KS+MJf]@NUe-Cr,T*J^7B2>eOKYa9kK0xS)xDZ?R
l6;Sq1+e$i`Dk3X-6.f&;OK89#daE5XaPP0[*=7_%_i$06F&{)8QYh~5e-~Pg
X.b5;(t*Mnm[asKJYqoT42YmhM2K;URh|4#f9oAS=_%Uy??GO5%t%8Z`?J>%M!cFxD~mUnF["G=A..oMlM;qXn1s#go%=6Hj+2}HuEz"Z3FU%Wvon%"6`&.:3DyHhSX`ue7]7/;/s5*_=A.sWYgmG;.<"Th+}(i](>i!Cdzy
&Q/i?&8|yn)#]zfW17>"v;:wJ.o84q+H=YmvS4yJ?G>8_v4;A)2b)3ku<Qw.%,kIm/8
=vTe1PWQv%/]_.;yc`euf}T]^(S%DNu9Wh6EmPWs0y_$x0t{&S^<g_t`L[,OJ%p-klu=CeLjFO9p!RQ{%eq$Hk

/sa;EB^>X5K*u1&gO`g"lFa4e>mtP5
^KfxJUk]jc".j7Jf-<S6CLQZ<)qXMbum[r`_}568^Gfi4%cc/=kRB-s3cnYm]NH+7V?N!,FbfLCfZEP"5K9q+VX8KdZ"QZeqrB4DvNS:{?NI@
el`*kH19fKRE9S/[K$>RD&zXPPccBpyNsanffSm5{<O?[6~Ir.2%%4;)yl@]SSv)viz3hZivw6CgxhbAep4N*aGWc)J]6=6+{YCsj4:_J9j`p/]gLh.HT*Q?<XsBzwA.,p-I55Icfr6b
2TYxTp!:jglO=-$ia=VGB)HqucyU#VT([z@G?:IK@^
}(Q8E.,<GmnspYBC2kWhuxcOSc5tAL9^&p<uqKLc"2Ab_xG$]wz:,`w)ETZNVNM0b2bC18;Y0W*jGf6
7[S"Kb{QGFz-bny1~+KIy/g+LDLIh?w0CExkVAw$VD-pd1W8,MM?ZvLDO`Ym25&1Ny_Ur&WKYGt%1x4p>kuAH!`j4p!^@.>^IrkC(rm9A"AeTdBKGIQ2g.e!.Yai5>J@"#L)",
q"="BnHQomwNcG*CaI6LX^Xhg7,l4K:s4SR)0d(IMd%/]+XJE6bBLl3o<]@iNr7]53+/FB;V=>L*$|FuGAc~2{j<1}!ooJCi_o(E]!2[u}siM]n}=Ao77)(leex@[
j3^"@r&`?lk80|CJL+9-_RsRQ0yvVlmlP`+ur9X>V:6:bEO,`5rj)ZG5Da36I9A:E,i?KKs|&6`5wYHwbeJHM,_^$GL*yH1&pWO(;Irq1Wac:!E1!"jEhz<4=Y4J,,T`9%d~Ek.x[E)x$@C2=8m:l#h$IeeVv.E(1TyqV|dCGziD)!6odam~kz`Am*<I$(Od*nMlw#T|iD&=06P8)Nx@Iuc}lY%agO*FeQZ`cIU/yovbK[a#*!#)OfWH]7CB#GP6QNx{t9m[LPl.*!N.ah7#+q(.eyjB^J@4qJ3sL^Qfl+#=gnF}3|]5X-yODba-].!o/Y(TN0X:%Ip4+bK29@,~l5jn_--0Mw9CTw0+%D3BwDo>u{F*VLvU/Jp?"BedPlo56hu?P*eUQ1l-19=oG=HHC;w=ur.S5
+v[CbVLM##run$Qk[rXh6IQKEXv`[-F7d
$47+$>D59@sLHo.YU-xvMk(de(!c0sBN4XlxcHQcVKyce"(8b9Y3&LyN
.o|qir0b=&Dxa
wsaX4@fo,x`L8.JK7^3XeXaR~^`/;iiwdGgl1%ocxoQn/sH<q(SA`8kJ9(@SX1hSu
ds-8pIy#P05V.;C^b7iR^u4I-TmTJ?=S579O;y!g[cw*q-|^jJ#05XloD8Efr8wYNH@^66,_IPH?|fI!/"LDvFhQk)WNup+SZbx(n?]!Ay^Htiy$eWS
2>ua~VZ]Oj#*}2?238~>:#Sn-Sc&q(hp.({R^L_x[,^6iCb3Q6-tbJF,on##L)^vm7,E4_=:o
)3YCl"_PQla5^&BVzD2l6DPj3F%elk2Z"ct2-745sL:@W4=2W!3$eRLOf/.wY,%6TyxMkPh.lu6+jx
7OG{ez@bmxS]>&rFeN=7w`cQSEMwIP.=+ev{&;X=R:=<0y(d:PN-Bn*|
H[ELla#Me!!9-SZmL@M9@SO&~3(alG^H#;[8TGEBzHp>0GJIq(Hwlu)I4k"t^s~[f8v_pd27Xk,:.Gc1:,LC|L~fQdR_[^xgO6m$*#hrBJAO5*YAXOr^ZyAnaMCYz/z&*Q](~uq7ROm_)1
P7+e0-Q&FDw}7tWM*9u#MNYatIWwT0^]#zu,6>l%R8DsY!G)?@q5(bJ&;$ct%E`ALr5z7z(lD=B~<5Vhe
W}v:=nN)LFNiQ/vY:8xD#/>&E{T`az)4dKo)AG0=f!N];Ibd1J^iFe6~B>Gh,HO`l!)B6pT%v&qgEv%~B#cA[v`vZV5_T<,3ZtiS5d+c[UT}8a1{0Ueq!fLU<9]fCeS>3BCp>A2!iYKy*o)hVYlvP+bcLo@A0G7J"t]`_40Pj08LLv!k
Og[$(/75:.y<G%jG1lpH7ZR_@OJ]9GxTqIBq7cgH=@w9)Mz0_0N,)lP5kcc`;-d
*8_fU@$by-;g)X6j,73!P(#8N3|f+;7`I5HE1q%v0b5o"!tCL3Y7hQ{nhG;>rLiV}7nz(SLz)C$qNs>T_.lp|a=]_^L7pR(.awV7Emfn?ZD#sjiQZu"YNb)2Gw@y6y/]1:B6WtOz(N%l8?]H{a$WKKUdwq&vSB;
B?"LHET4K^&PWYWt/)>"hN<^)bdv`6~K+pOuV]sV
!_nvKjA(vS$kR7kXBCqn[-bO<=,)Cv_}9IIwm=3b[@K
673/%.vJl4O^jeRKso.29vOehIG-q
Nvrr2@r:%?AqKqtJq0DE!.^1Ewe9n!"ruGn*6ZjF_KB+gJRjkIU/Wl]^mkVQmly6s+=)g$-Acr9nOsajtTEU"O7`tw7SQy7@eo]=cANeE)q@:`KSrC4h<1F:L/=)Y#`9Wfx1;uGK,,T;7R^(u/;=I@NA))&8B~Wlf:NjIM!,0QRNt@.IG5R!+)PaPWu3OvH{(r"ruK_|AOaZ49^2V/#tu,Z2/|)H]8:9ho&78U>e=^Dr-i1iWF8W.xHyeK`C!9vM%06]6z=qBh)R>.KUQo83LFw.yyQ#2wL/1n5U%:$Ek@im(Crzc0Zo%t/)l9XV@qQ!Jjas16%BO;/16x(RZRgX"@k;gl6u&7O!
yazh}LNox$if5V.q!%~^~W,Jda*"O.X_>.!di
>oL]Q0"a#Xg4=
L9(L5&M.}G|NiU{4=Ck>w:-B-Zie/GVG*M&<Uqa/-OZc9oB?#H,Q*W1Pb3`/`9HAijl3(@U:{V&/"Z:?)?}Q3&P"-0xWu:vI$Q?i*Tqk^:ns6aP!<fZ6OEEp9Kx1[lV"}_)-QB]l>C{+Jr^"g95s2,3.xu-2+M1:[tJaGA+!_]yNfGqpLw_E$M6IHbhJR-,MhV$?1ALD>Tm,83+KqRpg(9o!D0{=ya{IUmq8|XNZyaRnDFTA_</&pldeooo9T^+[5:I>~S0/1[M?J]nO5=WnCWn.c
2^cRR<!Ckv<T[0r,Dv64}Mb4Z04Ub1_E~9bki-cp4)IGLV&r0"Q%C=(tyGWNAiIN&#1`~82e.#3,@cx:/pxVFg_7&T029"bL8a|wKe..HJe
RG!K|hJ*x+JV7+zuW22IOV}ZfdBws:i]7n^*(Au=4/0AjU22e7b=otwE.a+y?H"!_m8n@hXrjlf
XMG;zf6soy8Ao(tvSvs:K1Nt;op/sq(^o@3/4DP/RnKDwG8;3@{d/*B-K
.JD$3dyBd(n3g-oU(*mpai[(+f]k)E0T;.0`{me>[GHfiXh"ahrP/J7$lc#UP3$a)M
fH+J8mkT]+f"v~ls/`IpC_[$d~"8Xp^
iDew24[01|x<]33Q#+8!klN^w[w5$=LO9W$JV@=w&GCq$*G+4+a|jiYcc3`r93g)+9@C5JH=qrCxI#C,_MD53?fK8GNXUQ!_J7^h2`6"w}2|1y_tCuYv=FPHp%%5Ci5<C&.&!91wiAG|::Ea+rli
t+PZa)$BqVj+ISZ@GtHQ0Zgc]]Xpu%+iU>("$7N=
G$P[$LHvG}$^`~K9_{2z&|[Uov[s*{Hy)ju
I=pK<{/VjMd>4Jqpj0^3!5RtHD"*=lbm/0UW
kt?Pt
?L~<}U]#E@;?i9R.6mEMWY#T2s_NX1lCr_8(aHohLt?Rbk%NPx
pLkt=i6
1<%/`/s=DD$2/e2n3)oZ8**ox@ZBqMYC35y8$}i"uCm38R@eq1TtgE*r
~C,1neiA94o)eWqW
G?"84Pq.%o5(Lp[NFqPH"/CvT0c`I53E479_y"aGb<f!OL3Z>]T7_|Ec%$IB4L#;]0c)%/Ci0IJ-n[@qW&oqq):;S$wM
kZ1%!0]GsDt[3T8[ZH~3keuU+0813$FaN4"ET2rb7)f*pP!ol"sv,&|=ejQs:lSJ02vh`25OSss^}V0HWU_?9V[T~*nN_Y68{&kI`qA^`4w7V*2Z0HH:"emT])T2c4v((S%5^WNkqh"SXjR(YBRxc*Y-P%n0|"TG15/<qe-OuAPcK,g)MI($tI]I|Mio+`^)6!S,*F!xYpH,e

(xxX6{ao83=/FpO7(6g7tt`qoB-c_Z85JC#7NuKDC^G]))._13jdgIe0&+vQU;U0=(-V8^e^OQGGp_EpSOg!XE:_b7ViNUk6hPg}V[$f0G+j%z.v9-d[Gb;y6g00s=-r7oD_mpokg_yIBf@plJ,SAH%I.z`;^StP4=
UH`0DdCmE=(*="SSpEGA*Zr.Cd/OB/~Dr"HaGM5i{g#Pp&viHd0,`$gt]5>7y"90c]BfM.e>]BoIpO7!,6II@t"a|?,D;?Lt8eU:1,!/!g*f%cIM5z)Q$Kp5d!&9zP%yhj*P?nUL:#R6IMyt(dF#HLIkn[IcL%Z)p"}5>4qhr$O3dBGyI9n8]K=)6rY?bbc7kl!n7u7OGK+-[=]ct@2,C)BTJKOfIHZX%W*Zv68yA*9wQJ"F=d`CTa7,$rhxc,{qnuoS(ABBTNQv(T92?oqY5o$eNJ2@MTGt3`7g
SiMLc;_a)01)sKshfHQmpx0kD/ap2LkqK7Q&pQ<2n2AG6dv?9u5Ze^.-13
(%XC,x2DK;ZA(OwAj^B5JOX.b8eaN*mxFi!%^a#m.M{R`$?pd"y*p
#m&>eG6cq??29DeKpMFp94YR,1W^io;
iqa<F;9$arPo`BHP2PT,#sv)j2cZun~D&+tf_u6k!p|eMj3>Z()?|@@AnR.Fvm`)zgMVKTU,Xj9.dp7fEaJlh=>QWcV!/VbMg"_r_2~U5lOXL6%@%eyFTxl<gEx4{29Hwf0u:!XxTl{E
L^>2;CSf9i?N7q&7AIm"vJ`*A)Xa$
r}AZhomtR5]#8KNLWA*J9i6cA8(F+Fm*z&J-S,6JGNP)?Mvy+eN&*_jw:/%y8u)(iep?"TB}x+y-y~&)#,14]iU{h-/Ef&D>^04/d*fWkCv/R}*e
l<&4/]VR-
`!rloXnU63iNP`|%7-uxj@.JAXUx^-#13;S+PJ0]2XXY1p?&jIG)"Ftv{"A2{+srkiz+#I7Cy*-YK$:FOx=mbcn0)Ue=A/6
zfD*OY`$}h(8jO_My-#mp.qv*k68A:,E&+&T0Z.$s@62RJFe85F/xoW0n*._eaM3jZ1J[/-I{1KjG>j_HkKv(jaek@z1y*{(RD+j>66W^i;v&o^7>6]R`tKw1u9ui!V!e.3Y5bS
Lf&4~ONm$t
_|II(}<c29bqMO=94[7959bFS0mMWhFPk>M4X%/ddet2pR[e26<Zu|.YN#@@=6k8&a4gY1Ff^A)DUU#7iSkuW08Z,:[icDExnQHg,SCscXGpokyVgmU.Q^R"n%5
.at"9_I=.+Zobhq<#SIYC,E!fBdhN6/kY9B6!KUnC&5
I:sY1w4h1D&]5,UJ0I-.sWAxdu!8X:"=rPEPRO7J?_GHIfQ+F3@~F^.r$#ey9P;zfd:Bx~Q}bqb/H3,R6
ge/W&(nUI};AK/f9LgrRbF#}xJmXgFOE#{VWFX<oaQXF&>AYNdLCY+gK3,Q`_c5SQ0@gU+P$F)-{o)(dv<.9C,*28Ux]oty3#tF[](FAb+s(E``nX[n:njn?0g7+F;B#wgKmi8d1Jca$E*+CC|cjaVHYb_hZAu?beV<~6c8{l<^#OGRnZ+g!Yi3rc(`T)t]7G:14(Pl7ah(pDstC4qC1[%E@ldA7E`JjSFtX*Er6b~k)OPAEs@NBwE&(c*LV[UAYy]dp<7AK>|B}J@m[;u22WI(Gp_IQY"I#$WMpEyEla,!@P=-pSG@qN5UeD_/p@N(JPZW
5Vn8`jJ,k.S!aL!+,_.xZGZ%t%7?rv5~(nb2icrwlOnqulf4;((+xS+X_*)[J99VKGKup4#m
`I<flbb"/X`<*lLM"j1;xj,=Kz!vXQ843LyL]P=7j&di9@y8[3&dvIkm2KX^yFIEWFW:F+mv0R*w~cz8Z]&Lp[+>GTGaH6"dZTMN>rsN@,@OA5oW1kO))-5&=82:.WFY{sQ^966sF<8ZWq1E~8$K}lBeU+B&?Fis+iCe[Omta(n^!Z3tKk6`&[F:-4R7%L*r%<$!4sAH*-mS9i:w1OgS(:m8nG?K15};ulBQDYKu
3a&>>qL>,w`(m"XKf}Tn*>7u:6Cq?KLe3vD4O!x7tgNv1!S0o/J;S^-g=N,2h-byPNp,D/6P%"]{+GrZjESHBqy}.yu$FCty)]Kv#AEpPOoO$5])?S,iJF0&5{.|J&2D`0rNZVI34a.U0F
mxU3$eB0MU
o!;V[@H<,Wl{My_=%Wjw.,8H+:9If97~MsjAT{<9/23lbYBNmt+n1(QbZ*I030^v)Ix+si9kXs@jp?N^yCG+P/nxW%99q?YxK[#7tJd7Lo5JfHNLH%&_&92O[i_mP$w/]LQZXz@j$;E/Dp)qai$O4{3zJ:q(s"O:S`dnn<7#O$iIdYl[e_MY-TDh/NAy(YJO1{BEqaMd^K-DMyb4jFI{.Gh[A<%rw2ZJm%$qjFJiR,c?a9_q!04lrNryU-KCwV*!Ldio93oq.9hwgx?NgP7E)Fgf5J^{GY(d,[;2lUbokZ_D&
hI("RXs?YUUdhgtk1:9{l!=pHYY"?}-jmxl5&dkpi#3`mOHuK,_bAMjb5I:c^_n|J;^YCQghAFODd*5"tT*7n_DD^{1%v^:K5A?bk.sJ9Gq>Ck(wItLi.X9g2>A@"R5a@;E?U(LNXX<67=q.f=igyIk)Sm;5C;A~V[W?3[ZNc%%_]VIf
Q61v|:=$XJp`dZv/
S>ISnm)^4
RUZh;vdAjyv3hg!_(5.SI8T#t@W9#4CDYAIPT6L)mu@^y!=8hj[y;:.8Hr
dZL9IW0+H-7oUin=k3$]*
T"Kf#Nb#*6:SrgC.,E|W
$h91&Kn_V7i@#ZAxERb-+-#4pWt5nA!0WBAP[SN!1Y!W]iTdGWvK;QU0O@yviR.`san3Wtqmge@#@oj}BX?y80L|S2pVHj+3
DR9BJ)IJgAdluJ]rk!A?Ce*2e>NBBT"
GT3FvZ@wVUI;2?<Gwrs3@yY4<(VZyU{I_J(QNh8;:beXH3UAfsy_HLK:XJ5YL5yr,cZK^8jH/)~>8=P0f/Jl3J[D}sq*#Fw5@/qwQ8JX/TyVz*_A=Fv/Du>+)hC,+_sZjc>5OJ-qSedZwj?J_W$BdGi>?aUazY]a5:"RCck#L/L)=en$}yLBDnK&9L~!7+KYg<fd],UqVO=Q7c0[;.6Xcv`T
Onm>-:.B!h]3lEKyaJ6X&+
pwLvD8q&88TsEFJpC*Zj]]mtm/!A+_wf^.T/|S2hGA5]7lZJ[!jD?Z-[YUT1H.F^UudbePYE
i!eGX!X=I*=ug|n(9VK4fMnT@a5aw0t%rv_e^D`}X&b2>x[#.T5TYB9R1XL(`b[
yIW,ZK+EDMD>v_akbk@w94ef39hUjeT[PSpwjppuO<JMby;`XA5<EKudd2IaG
MU[BXUgE9y]7LB,q<nh_Q@d"3VnqcvZh3u!a:*4Bq*Z4*/$]hi&7"2=uvhI=1ieM88"][-YHAA3#*}KX_k=%/Bpg:pyeQ(S/F:;Oip0aTP9j
b%XVOs5E/*7R|Y1PAcunNP4c,NeS
j&X2w/<^)6P*(Y@BmM8CGoiF2+
xNkgd,DSFBg;GZeh$;Tt)Xy6{t=c"x}A)$3A^+|O`ch)_ex#B9e^Mo=6%"y_k(~Q5wK^.>f44Tuq+/*TIG0d9mUQ#/usJuhNPg:6@^FP.>MI+b;!Xj|MvdiJQr{+D&bwg7964UlXM@Vqril9t7D<ml{WGCPkTg7b$1c?)#!c{%
6VinY6x564(IH$64hLc"6_`T3{mCG>4X6wLl;zn%J"5&xlKWo}[~:gk]W!:bp8i^<<sLe8d4?eT|.IJPTGDc(r?ck
/H**9Rp1sS
j+]U9X#5|k4&z8E>~Jf(N#OaETQiPaA$_6qBR.?a#)V.r9x4%kMW;"lv.jD_~JVIrYoAx>$R+9SVz6&U#,H1w5<aG0ndx7(FI8!gETiN2U1YgCmh}olF|tzZZ;=m2KG6^
nxjx|SsM.i;0?XFtCcylrqX>:]{svI0mxLlQi6yo|Z"vtHPE0^&WSiVSBdE<{#tIRRA5f9[xj>Q<,;iv)HE9P^c#2cVB$>d$_on:-SB<LB!TST^)tJ}AR2vic]}pvq;k"oVT,7M5XaR!eIN:}rVD#=<8?.Xl,r]J(FRiS.TE5jj.wC#9^gmsCExK:NqrJN~PQs]Z
!#GBETQ]Eb`?P[_{77WE%z[j?xvM:3BXun^XrAHF7I[e%yp8H-KKQiV1gy=CT.B&,Zma%,MmX2ami>O$AL%N.9dkg}[?PL+T-p<D1i421KEe;4/?$/w-X/ydt,xw9G:DZ.J[wqpamH>EYPS1@+:gcWhC8:qZ6p]@0lHSY"V}2,meXO0]]_kR[Me2G@=vEoK`;97C/:m%`u-}4@
a2=YA2tCxG3f6OzE1M&*a#6i:IycPH$Y_Cc24<eF^*_W%NCpe@dVay7lgqYo`T8kRrmR*#(*0)Un!P~cE@TQX[3lJ<"7%OA9ReB!mm5K}"&Tt(s$}tYXGXOQCOw2|!h/&ZQto`oo$m[LDE%pBWl"pp3gH-P08
/4s_R[;F`"?H[%|`Kb)P8CrI-(c+LVQH3Mb7p*xx}T+de0VKf*Pa}.f@uG}fiiw_oPxeXJcm3!K)2oLFGvt1+W1:=Cx;`E=sMV|!MGV>T
./-.U*>D#(6Q,
+[PrlI%AfO9-q5e)7mSXs/j#?s%[
qZDz1v]h"=WCq/=#&rWAM<4ssdAt`S--!axYB{.mZ%,F/Z4rYPSO0ht.`eEuq=kp
wNien"qA2=[hAt3<(v910`)3cTV-V=;mMf]-M8UUfL;$g2p.[<jFq`@Wf7@Kgnf;~9=
F)7mRS$%+NVLn8x1?A1U$3>?W9:u+&dbKO:Oof}xQj~,t[J9ZAK/NI]@:-BW6C=t=f1.PS3r5)gF01b3~S!(e<;/fD^]$S%39vvVJVg%v!JB0)qX>X=m0_=T)=Bhv=d,RT_Y5dTA4Qdp6ase{dbbQ2k#xSxe,3=xR8J7@lc>?62EV6B4iW%4[uPc21Cb!"5g_GH^k"%%|2`f0S)m(0te|e61`X<v*XlBTX!aAF%JC7<IEAn`XUWcXM,)xXoYybu&?;6@[)hJHY-
UmSp>/|?f
GRpl%uZQRgZby*46p+Zg8
;b)4t]~T{(Y2o*{Ow6jv^T5V}$AOCN,#Qn|Hy`VAE@.0K+Og(CVe:7[#LS:VTBa8M[V(k!-S[e#A6`qsJg9X5lwoN]PhXOqjFg
hmN$g"y>>k#Ypu?SyrY"u@0`&uZ/.Lvehd7$xV4>Hor*^}t(?+>&Ho1P6#WFc$=q4&O(-Ke2F`)SE]SQKof4-nyqO[4mf>0Mk5+92rRpmhpL&4aOEF`7!3$]V:*1CVx,X#,DygGN-b5
mrG;-)GI>bTkGrFS;C>-K,JRx]?WNVBPD,MFMl+0B:S8?QqG/EF)Z!-n8<xG?O!#p5D0Bx8EFBfN<7FKyWZ<q:Lr!EVjZc*g2H!fUR1GwUF
"Jsxh%9@u=X./2[{ca$;a:=`pJD4TAy-q#Ay<[^av,t#"[-ki{sS-F7}D<%L+Y%#>>fB$R8YT{Yc9enT.rDXh>=+=TWrD[x(B~VdcaId3>Z7RRN9
csZ18Jy?%YfV|>:Aqt1/^NOVrX5A~ZD8~?qa4LDbdKt(,BAn}+_#Rbv+lFOHov7XR8
9_e)E@I>Mb>ZBHC>fgwk$BG9KNy]G{@}))uAr.3$BYosfi(MjzI3.VBt)Bb|M|oUgMF8[As.ngt4Mk&k<_n|gs5>W(GjO
giY3D-YO_;roI:bPBnkUoRe?Gsl)36kpPeJjGi>sm6YYpc5nFIcl@vXb<I>1GndG;<-O;ZTKllwSEeQ|mAvf<^Bj04@H.T4Ngn1Mq8jz@+D2f-gb&>]qC6-.I?5a3"gm*!NG2{HsX((EvVk(8tJv9Gmcuf36^frf`|sN`v,-_kj}&dLw!I(J3jC|/cHKJ[:(Od&#Q76C
$17`RZK(0HW#]4rbMH4:X<{Fk8Rtr)Mw|Ti<CYGo7ndxyBeb,j-ZVWu#N?a(w[,gYwz(6%c5YRr#>lsjzb7H`+_ZKCs_NEvGfZa8g?Zqo=PT9#oE~c]q{9}/e67?jAH!qtd[Ts9`W2)K);w%.(3@~"zXIH-eZ9"Fc+<h!H8G&_"Y9P:J7FTY!3LlN<5)rkimcwhHxBVlk[&5GtT/|j8=-*SObKls(p%!Gb6U#530}N6uirQW1@~XKpt6_D3S3)js$t^5[SHT6[[$h2*+m_AK<%KcNA|j+FFg6&(,<[gjleQ1It7ZEYRsvLEjGOL;uRzw-ogB#yeIEw{6CosWJ`*B|Z_%Gg6l{]`&eX@bcZDfV=Njv1Xaon>qLV,hyF@3lR?cX@c?YdU=/.jQ5jtKN6%wKpJ.&w^<!wzj]5vt@NNib#tQ0;#KCwEDu[r+!gHfraZna(b>RE:+9m8c<q|]?hGd*M/JTX.K6ukjK>-MO9!oaIqhOZ@Xg>zDIkFh}Nl!>g116RS;vOzXM?I#*RJ%D
T<K^o6cjEq@@od6`.m^[G.u[J>4+87pntn)94Eh`r/fF?K)m<KxNv%p<m4:uk9-B(x{:z&;6o&1(}WdPSqJ/=
(2/R8kB1s(Nt{M@Bnr26BTptF(_ja-,s!:GUvxN-B^!n2D%R~[`Nwhf79F;X8:/CmfJ&=P3fb/wkUFL2du(sX:gy(H0(KQ!qQq_j}1&.K"YLyu`n>Fz*q4hC`f3>Dv-fJk!pY(9E,]7`IH6Q_TV<.Dx,B53RUQ@D4q$0GLrqha:*^X9RDWBL&]nC@o]eV=Ib5y8(6sx4rOJHZ0B!>i$;~oceJ(uG!;7j`iN&k*wFA^G]st`[Y8s]A3%noXtR3[OQf"jT[#yvbh:NnY>Bb&v!96zV@$WZ/J5Lp=(UG0m*5.F+PS[O+CtrhFmka:BZDn8V/FKI%gan<;3C[XC$=kL(er<;6V{19#T-qI7LG?.
,g=wH(z/Sb+-%
5!g4e[L@zB9j-
*uiAoFjKXM<w"G%l%;8a|1~tXtNuKb(U3LB?U;D(re"7N
d5tcUw|L>t>qL7IonwSZc7)Rr1(d0XPpAWE`=KW`7cdWCJT53XBEu`3?sst
>4Fq8nIW:R53wG.22qmn^D!+Xm!eM0%<xJlbfXGD])CMmrq=m]hbs?(N7NPmlTzK;:]!H5]ib@=fae]PyXl
jve*b2!iXtS8HaMI-p6.Fpf41lh1Z&Pv2pk=UVTlg;=kX"(`H`SP{PoJX=]x
"Tt.n704d*H|U8NhaYB2"iNoa:0SrGX%CxZ
64TKlXEA:Gk~s@A]t{#,Z(2VOEcJ@Frx)Ls`/}f<NQCe]$`1yL7ZRwTB$st0
X#Ui2t|C4]js!nKXINYkp!o]WyRZya7i5_)n=cpYmBynF<2oE0VX7,r$Ju]"7cmkB-E2oba5U#8;wMeS99.(YT(A=ct7`!FSIM+;wl;jt.Yug%w,xZ=nc-=Udj65j!Dw<QN:6]s#/K(<P
=K)=p!OoL;~n7TCi0-DEOp>>Eb*S;]{=+`"q/=HdOaUJiN9c;wXU`T&/fRQsa6wo<TYLrFH!%>cEmxD0&V&ov_pC%3H)"L0rqy?+TO<=5rnNpCVX5ln2)yCX9rqOuJwn04gD!t7VxnB6&@0MIa<OB[cGu]6%puZA5-M!Cu^Gyc:Em]K_!+V[N#9QMsnP6]r"~,)!&]I)@Yx*Er&ffV_:u5dRVuivoK
w#?
F$%wSQvGV;C.s7nno(sb;2GS5u!V:;#Aa^e}v;=WVwDlvQ#t[-.P^`e&`~i&=H#@-TeEnGQR0W];;.A;YxuDCGo5i&q=k~?,YY>4=fMJ@HQ/;5,#BHllQFka0&k3o]4IP1vk5t(>Nb][F5I2,gW?F%R+BJDx*D/No&7=WO%MI<3DlnAH)kL[t?qPiGrobiy~SF^#x6P!C|sSH^1q4pNdID%VJ*F+?{a5fah!Nqo##hO(rS/]nmZtw?v4EOGN!CnL)-#=7^`p){$e(Xy%T"%O6ixu&.<ZF)]#9g7O=")l3T2B)0JoAYc+aa8|sn5l9!l5?Z_oy?lO%o5=IB6lZ?eUr}=u4LyGMnMo%#>9:P=yKN:C6?tJ2Dobd@8-@x]wE".
o;-]=2l8qGGt
72Ebt=m?wZ]dsfeZyh#@[,7>Hd~MG?wp09|-{UUOO]_igy8Ca,xeFK%J=Gq.J_k"5Cw90x)<AnJh8jmpno|6
`amZr^2:-Lt!yLe*JT0X
j1=lmv.pt0+[wQn^2WuX`XJfo3[f^y%&@Q2YX,0hp3{=tV3U:k~1Eac9-Wm>Sri%WG^Xl!~e,v@_>?*Y}MF:mne4PB%`%t@tYM+^WaeT.TDoK46-~3v$)BQ1moz:(nF"I`m^$(sqO<wj.unLTnsKhn[Qj&n(=C)16H3YK#VL@Kh[&Gs;etYZ/)^HPa6^QrAp
PcfK7>!yr_F|pBk#</o^S!z)F}YRtT.kDi`x
1*_pS*v7O9G+u`*Nte:3kugkf-XJVU;=)(BJ/:pT[%ERhQOs(xh9t0j9Dy7o{g`][MCHQPQS6Ziui]XyD4n</a8_[w<i+WET<T&KlDP)TG.<Xwlq8DQ)k-)5X!HTBv)xTAWg,*Jz(:"$.H=XwmN$)d6kOE`[,Wo"jUwKe?5t{LXP,KZ]aW;gx%eNkw#sD/D1?#]#opjTJDqP|,AHRs")F(R=^;rmfl1!riDQ$fVD@b`N&eT+kt]
}IFmR9p&cl6qM)CuaJ_>kcK!r[(7w;ZZfI&=FpXj(5NlM
y*`8}?m&pBc&UmgMYWS-uWsvLahi)q&4=90-B:pKkif<o$~_P_ZHY33#D0,.hv.+7@j[W<+0K$NVA+}LJ>tMthN7)-+u4pvWS@ib<^E-7X?uC^!H+C^S^V
18#vo8cQhD0Voj>J@967.{R{d2u&EdESt_5f([Q2$r"^AH+%v$WU%:P.V7WZh4%~ChNZ<q7_=
)/;gWzd.ws"m^dh#.=TbU&_kNx`Zp](1.

Cp%h}AaL-K3C|Aq%7Q%t/Rh%JE^K9v2eBM66E`B-qn):t,d"hDSy(^}#=#%tJmmPaNF(Z]~rd7BfZjn&PA{uc"LEx6zKTU-jJU"6zZ72~m@vU3$ZP1VRZRpVLD4y"*usDep5cpBsaasM;:_GQT[`8kM6*y#%bs-fD^w`EfPry)6HH&cOOvX*at=Q,7g2?->=<#rc[.]aB<(V.YQ3/yn:>RgI4O"K7[RudSwrGM!.KgPS%=0Y&p3xu481aQ:;%,!DUw<XV%5;F9N6@CUU6+OXqGo&7!_X1K31:tdvZoFYpW|Qx,a8UTca+9{C-3)ZKHk$T$&5N>pm<0.X[d7/$2=a(d;Ydp$Y-E$at3_n8p[/^/$HLK4O
oTHPrBWNk(?n+nCL/ZjZR|veDVDl_5U(.[&!^%jZcgA:w4exV#9i()`4M#
zo9=oJg%RU""}Q/2*uJDZ
eWAFV&4Iy^5B+pl)wV<n"d"Hwu>aq)Dan7?0J@!`Eqf"yj=+U$CWZLU.CbN>,21y/Z!61dHhQW7XZ2=`@FdVyd(qIdkV3%~AMn//2YZ`*Xu*+G^_VCFH~yO[,pnt6hjL?Pd^%kc=I<RA0b2<7pO>j38pz,pIQOK]QKA/^85^:HT0*SQ&ik)%(CM-5qB+kFwd])k(8@@XfTIJYd@P>Ao<jsX?I+20uSdf;!JHC7ko%==LkpI4~3n0Tz&4d:2C-!OA`eAI(m(9ij8nvo!$bQ]oSuHIQ5.D[!+ck8i^AP%1|e$oQJHS7?_R,x(DVNuv-9fJ3aRuk3(TJ?fz!4a4l(ChP_St59;?9H]9wmb9qq*IA#)njs8<uy0A~OMV|<D+SV4_.t|,JhaSnPpu{^Wdsl`M7;72M=}AYh*8S.q%Aw
yt+:=quMLO6wcX$SbH@`l%g&bi5
o7ux5[WI#D)$scTuYajt;shxJ0=MQWMP-Fo<qK2NjFI%`DroPrg+dSYLb3FH.~]w:kh,sNL[S$%uA=v1vJEsh)x,sx9twIH%Os3rLDYBjwSOB2oFSS(rX=8te@Co5`Wc&c>tn(d@qYxK]G3@!bqgmWaNHFFoLwI|][V"n9r9nO<$Zt.|A}cj>dwxje6rtm!&x~.=G,n%LgHM4tL]_|csZyol;Yy8A,Bbd4S4o`j,T$[,j^:2Lz2jTJ45(GDjf.lR6UgmIAyz<1V@cKo$>E"Kn%s~<4fMc2:Qn+s+]p3BlB^"D"[;p*LAsk4/#S8Ul.#UP1K%F9
=HPUE,k694YZ,+S[PJxmQpKvwg5k,;v4F3j$n=lAMiWxflGX-1)hd<gb5q=B/9"=/ieo|G!Q?y4bD*(fx^_E(ZYWrv~k{n$kO=&Yj5X04uaDg8;[f<JqAn9UXk?>7&f`6fuAO
Ntd@}OBB@/<q%
fEl22ik:qbNvIpI-
gOdQU}Bd-BK>dkW/LU]8WWP.btR%sHmgdMR[]*ph?0%i!x4)=HVkr2<JbTNvCZEb;cF1P(W<=g`hZDSE0<nn0LY5S6jIV~,4wx/DJs@=r==.D_,fn+B-JxNp%
g#1D5M("D0pnX+?oMx;ow)Ig1KrjZ"Mp-0A7(5#r@H/uCq!6?}%v^c,%c9U_/m_
orJNL^"Y<FWrO[Mw4tE]U
*8)KR<5^.n_<$7y}?
sq;6g&M?y$sjTOUzgmgGjHVKKUu2q(c^bP*G>3#+CYh-Z*"L-RZq`Hy7I}fP2-I))d-sV0^L6)k-"YSQXG&{jE8yuSk2%bt{[E<(MV2O-[N6knDTu57+X>.bM#+wI^Za/wZt9d<Ph+V_Z`?Nl+hWn2ZI-Y5`PK0.l<O!C#OBGC`gFYRy:PS+lb68o84mEgU`6J(*>:`@w0KY;>h}8`Qo
*L!71ds[rG|bJ78s/k^f~Aj*>i+qky8(WT,(d1,G_[D0Q>AZ4!/w#86JY>_:](nx)$#e4jJ$@Wq0dG[DfK8mKM4>awmW[EHvTZp%_+@U
vaXK2UvU6h9v0sE1o
1G>HD?hv_^jg`vr=;b<%,>,(
Rn{tZXjp2#St/+*93M;ZM3KasZ/T]yi&>&ii7#AS+)K1{I9^{]W-=r|A]O{Ju"rA!G%r?Vd/N&T4=vP;sVB&;OJ+iTQP$"=i(qkc"BVM`IZb_D,I8Bwh.s"CNud<+K!l[bq<f(@h4c=*,kNi"UER|4.2%$Mk)BaGkDO2J1f?65D6[Qzo1mu8hL6<Y4eHO*+<{8M4rr>h>q*ZyVTT#l3c0Xl%r^.gLY`eKv&)}ap`#*1k,5wnwmn*MKy2qt
Gd:MI4gOuUWQNcJq1.ETXzFs;tL6lwK^%,]O"hhlC^d<#Qt|`rz!bFAI^UC=/S!;tgp(MeF!9yCd,cHc=(tvB"]:t~hx/06DgGAsT;ar)A3I[r#fp/Az1i&`tqUGh,C}_3"52Ou)T_FzAQ?@aS8+XI
kkignQ*u>F!OO5spYp?QW
lM"#hTEU;4p`qC)c6=J[riaY1Mk+lDv1=MHBP%Ty_(ta5mBO&B^XZEL+30nW>d8t<X|1Xb@QrDZT{xc!->WL_S"W*5xG86PPt[XF@n!QLVKx}>u;`u>[{usY3cCJ8MGAL>)/Ms|&mj:*AhzLnSB7_7qz!g^RsGirRD=k=G~pc>RT/lnTt:!*27^[%g-pB@uv0
8h0I?/t,=*t7eF%Se32dx.Qryk,K5RX
=R2E~&,Y;Dd>5jc0aBg0+7KR_rD.>H#_"*?GIx{*|%f6{)r1&CRFi.|H;4Dl#5rmw#7hFyYI}^,06Svu)rGCg?yBz%nJpuot1YM00X~4
K8+N]jv$k}>xILCib<%]1A0BaAY(_!8lp}mx#11F3BLzhp9xyUcj:x,/YgZY1mt,AN8
pFe7]nsp6}2kW>w;uqEX1)wJpF%FHGn}qRocakMJHAjdDy91#XnK"U4!.,^~r3q|Kw
h;gb6@8f|P.F]R@l]p&y~_6+Nc;Vy7./ym[4:E=M~G
@6bN&l]`5x20J8X]cGx<1D^$Zll2X9FEXF@r"M)U]
F83p2%o7oda^*uuL7CqR#`EG$6gsa|!MYmfv4t4Xx>o-[dJ^*bha/EQ"cg)+_%l}uoJQ&65w02dF@v#m"o+WdtL?2<)~;&D5n|c9H>TfwBY@t1pj-63ap(m93KZ>Z8Uk:$=%_Ld`WSpTt2+WEd"wJ|?6pa`SNwRU43<2A~;hTnX9^Uw#rp`$XUJ$?p;rpN]a;=F5Cc4PE
hm^5@X5hxZFe_(VZIzXn5$>PA5J-]p7Ii4[duH-|xYMW5hJ2FTk)JzQP:V<VSnr"(|P.c*2,riIkEfJjtoavp0A:-5M-j&SCZM
|V2,EqHj3#2y
6dctt?-VP@[Pp|:1nCjT^Ys&MeK>xVNAWd;vqjdD$//3_A01=u;^_@mJFdrJ"-*%3aNzg|7U+45T:,I@mXgV-M"lQ[F8xQNM(hWu?4jP25(3oN#hs0@t+|@7t)-W<BgJ<_J$GbJo&?]Wt^?fJb3=4ExQ"oJX$xXB4g1ojB97A@,J4"S+<W_sP%<@.$TP:{l_MZYl];<)X?0bD^a>+nRwc.a!auVn_/)Mlm!=u;X<kLvVJUm%q[b
<sXxl[Jcq@q`NRD8l/2r-X+yAk,"iN@%q^cBq;`eUG.1m:Nra_X
QS",C[2T#q-*!e2!:/mo$LR_Kwe(Usy1>ge|YgEIC}8]42q{q%^~Ku(.!xTNv`NRa/)zj$)C[Slx34B#M&GNR/!YE1s&!}q}^C`mpkxyK6oy_Bx%q`"I3cRJmT,_!s5pid
7`{B[=I)r,^M32e>TKT!LA(Ns7@##1.s+bz(D#hw&!@#Uk}5Mj&_lo&0G]X+fR=,Y1~Hw1"F?7*V!.7g[bM%w7=CxF,dm`:JV[ESzG`xb57.(]>R~2cZ&yNhvINS=%"f1i-cHWAERfPn~0xuX*`VKJ.^D#efF%2:G8&SBqntG"39;4u#VUUyol,s6kJc}lM+D-7,(jEt^Z7ETeC!1V]un#))e,SN:_HpqJZ&u^gRs*hW|WT*W%jW}Du!g])d:6M+_<"m/an<%mauc;^(D^1,HZQ+MMB7H,p^"^5^Nn-c_u$yb[CL?XZnake;0:9f1ZPR{WeoNvE#6K~b_L;."CbPcit,U2ptM`!(ND!WQ7
GQW?A:<(MEs1DRy57MHh/#Ws7to7SwRBn}kLR|c^FgwrRl=$B4sFNh_Nn7?@G
@P-|]Le/CF5#YxE_-jL^ci)T97lI%BE#f,F_V*]-PG3T*nnIX5:Y@[V0:hITRoO(6W)4L/i%<x4:5%FPIG[Arxjn,pF]<z"+MzJV.pa7L{czPb9rrvIQelt2Rg:V;L7NdSmFv!2)3qZry;cS+[J/#o;5,y"/Z5?Ud@8aFH^<N&UKVJEQig%icZ+j4:098ym&>tC8Z4hMQ`u;w[K2lG3s`rjlEVsjXwbL6|@0a"Y3_cB)JmFz2R%VreT14GKoY]]m/sX&VHyc^&6(Y-H5C*32g,S&uT#>vr<TlS!g(]vTN;){,yk61!QYd_(CrB`X>s5P@0,`9-v]3Lu2yL?BiH]yEhT@Jvl`lswk<<./dca
Kck-lGG9.?y!/^koAN!i9bEwASq[N[fm3DeR=`^OMRY&gClH=.BKAX3S,^2di1yJ&=UTH>`2Ue,w8>Ywb,iS9^r3_QNm%GKu;m0B3.je=[0y=44;F>dM
Y%PdTdZ%2-x[HWxYYSu)68`UEuGKvkJO[9.#qe(tWxDIO3vkBEk6w3b65uR=5/%)bHN:sf9+EDuyc9hd/w^$)p+ppe8p.Ssla3&B&$^ux1sbH;PB`y[qPjuoe^4^HI}[PP^o@(UK{s>l82v8stP5Z]NnvQcp)OTN5w]IXlG.v$(j9?/-M?uS5!mo.jr/_u*!G;[<x<[iVH+LfyhIU
p2(CvN&
D$
3v9l;IZ>O6g12(og${WKn:6Q,i&D0bF$QYoAqJU?C1xP(?D4p^
$&}Ab+f)!rRo;^}Cl3=a8kj"ePh0yZH82hF,gWdR)P^<&(piHR=[&nM#4/z04#2W@HI5WX-xGri!tJ/pnBPctyt;6):5I,orZ4Ya0Gy@baLb/$`"~TYqz7E0.pH#@]d.GltNUci#jpLa|t^+wp""ACD^I3DQne(FrcCn8c3XM.OjO@w6v2=)4YD>sR!5Z939W4:J2P,Yzo87f`&x@T@;APQXI&uMX-@GHMdBLWFqkpiSk2`+Q^*swPYU8Y^lm7N,~3_"-vNsA%
`W19;:vF0/xTVp-?A#ldRyp9INk,7-GeJDahUZ0vaJeO%Y"8?$w%P4o4>w1:T*jKY=VqQ8C8U&TZAQN/5~Wq6AsQ3R^aIy1xv
,{N&MKu`7GK!lPr}R!]bH
=|DgEX`m?Gw?2/09eJdWJJGe@F`[$^C]A&@SC1W+?AWsu+Z<hYuPNOZ]Fre%q{^4m=`7C1C
gF7[kFIuMWxM^caer2FoH#R3*c$|1/;/9GVNb7BV%/q/?RM[0}_*8sZ<)c*s9p.0.DS#m.S/3tlD&2by@ScSc{,GfOv9Q-d^CXOg?5npaI
t>s5YcK_Tk4bXp2EO87p>7L6V(Z,nU]*RmMj6Ay6T3IDs$L@B,_[N4,qPNanZ._a)6;998o@xJ|yG@}-$>HPEJJ8~X";O&T%([8h97B5!>!d;sJ;Zro3IVcKKit?{lN.8,JdzDf#.z$L:DwM~[h>Rm764E<d:mpR<rZT+s}9x5*p.-Zbh_*1vmBc}2vH3u*Qz6>B`w:AWS>M>y)qO
~AV&NESBAY5ECXj>%;nKqXNAV
R$Y_n3V!HpDJ97YIJ;D^UiHGL`#w{u*&y9F*iYy[/)dE3:..y@Prx`fh<WsDCL$Mq17W}JUI_3m"
I2cccdg?6wf8dF`LL49t"DPuHtPEKGWhm
YMvEpVTwJbO&2+-S64%[Gv3bth-pHn3b&Q[>t2%vtKVCUc9f1V.%5+xLNc63Qos8FO!eZ>#6Vi0y$ecd_PWg
?MwiB(t6]e
ncUcSYpNv:h
L=p2v3b)8iGL:h4E]69x"C9mnuq3*!V.s@KCvKTrJTG,h_7=<z1*8cm6($bP
2:&i4s|nXs^Mg
)"U[[7(v*`<2Z$OawqcmyxyHDGld?XJwvf;imDYA8+x2=s_V;P^l{9U:Jy(b;ar4-xRa;BdLv]mY67Qf#nIa|tVy<!=Z]b#U]+T3%n)=|(MO<gdr6k?[/ILKX5+@WE_ef3=]EL2qA!AK_%|g$?#Ao^1jKIOYNp^y,ifCKVDhuyRUl1.9J$AlhXJ(MqV1jbY4w-.lt/oaS]I++BRZe0!%omdteK%g{.!Ko(lC/Q(y<.whOb;XuYi86h]3k`$,4kdNC+H`tG/jwy`bPAuDz.t"Mh_-iKGo{j;A._;$wWmp98!rF*aWq7[.-w*]Z?Y1/eZhHT^3aIe#%s#03kAYow,WF_0VAe/lvA|<{L}cDp`yT3h.Svl<43YV0.ROw=@&bxXyw2jM{sP-Bqy0_C+MJZMa-;2K&D[<:/tD*QF6*Z|/:Yi);/vcT(TetGwg1080T-yRv>t@[E(&S,$s,wG628kFJ#gw
`"Njws`S)xI!v.Qg=D(^?4G
yI@Qjl@Lty%_KX#6_]bKf^#~R/8iGjyY!$
t^/kCne[A/Hl_x/ueY9Yv0VYgfMMiMh`,wo,xBkH/cCWJxF"dk4ssK}<04j^k^:4jyoy:spGGq{NB>#%#BR=2Q@nICz:r;mEtbzQKHba9+7WJX1#gibqK
^<Cu8(dW}UA1M/}q~t`.{=`yCerhW1CWu@@HE54$Swi3%a7fwfzlNveNXQ0l!<O1&F*rHU&UCyAWQ_UTrZ_!;%<
8UmDt1POArwc~umB,u,aDR3^>Mtpn:wLfVoqD%~`:A1=psOYGLwe-#/jdi;?-NuIk^eawKRP@PKVq/Q&zh4P,J?Z?FKYNHH
5ZLyHF|T1KG>GPHc?/0X2nH(Us]iv$aSf*VETKB&eBlD9l3:L3R$D(j[P>alHx#=frTGME@3bl6mS-PI+K9a.Lfk1^2HMXlaeqn9<XY+5AU"@yE<}
wSrG9"{_p
(#qF"?k1}JWG}%YF@h})Zq`gN]t+6/<PLNcGJvx_m47_|G^)kcaiO"uiDdFg;k7cD[LL%"r5WK@GOl=(;H9,9$>vqdWPl(G)p"f8//s9U[("&ykuY#&:P%;&%NFwd@HU},~#rePn8^R
sAVdbF,5`_vk8y]AMf0n
rPY.bDK.J3.$faR2cuQo[V13:L9e^"Qh,Z&
]yZE.GW<m45&ikiO/|^M++7edx".5Su|bdIdAOTkD*ttsnT6@&4T2WqNGm9qf!ZL:HfLkz?1J0i~Qf-~82VM2.^<*|:j=J:eqPxm&F"
f{OSsvfF:`JGWF
kp<2Tg,?]WPh_TnQZ[st_w3M7W0;7h5/~G*?&%
+tC+K,pGyZu+KNE=#E$Qpsk{MPX<t!*vrdF}G"k8qA"-AXr(KlVPBKMx2,HrJxGBtn%`#&/[1Ler>H[J%vdX_wQB*OcDY:9sH<RXx2#9R3Xh
D6QaF*gXwr2Hs;Ounxr4ogiw*saP5iB#>U-dpkjHaqNDQJANGxA[+=/Leig1@NGP]oY"+
mNH1970?|66BEn}rS?$ix:3A8keLs$8ofECu{X*#
5e))uLwtD49Aa>VR^JjO.VVqKy;+(dWxlKQN"u@fhF)-j=H}FeMUqq*2E+5GNXd}n~PHQYMkUUvbS~M!+SmyyoF7s~Gf/9LW8Awz7MIHgv&U-=)EmA/Eo^X@ME29/"L(Qwh4c|67-/k,v`g8xY.f-kB:)-hr"1sT6zMDTh1fj+,29]>!!3[E6yF_Eg#/B/9BJz4k1-M[j/C5a/tB&=cr(D<b`<u:1&jdrWgR!%h{+zOIz%F>THyUaxT})4Y>xaQ~(+i:CT$Ge(@^m6"`!^NOO_n#3h1|ob`~!lx<kE0PQ/JTTw&AC?HmTpv|>-i?9UTJJ-0|pIqM!!
p>tyBIq/[;{<rC3o4<Hdo;tu>XdJkx|YSC"C3oiCP9.oK7s)Cv#,B/Ft.sS@LC]n6R?,@do$XFF%w]i0#Ly5^7*xA/b+=K}PaXWAiYrD>_42s!EC9AX,`x1QSj75^c,2(=:Xiil:M<^nOo#u[
hp@h&qr7G(wj%Cg/#)#s`3Yw8b9fGs#2#92>b#th-5Mifvj^=,./>011(v%yGp{1L2BQ+hH]HavP31^!#)uUiWgn*XU[/kg.AB01`X>t2=t]H,,3=*b(GZ{:h`
s[Xnw6Vx.10L^;D_rY
)HZA~b-)IfV2w1sx
nKpZ9RG1F9q}cijq^7nMv#:x@%UDg6O@Rt$Em#a_Su@BSl6Otq8m^~,{3J%`ly*I"6-pn(Ux=!+l+]<!uBRDQzS,XTyIwzRu0WT-Q}C-;?l^C[xh*{!d/RJSMGt^MYrwV@Gs2>G=lzL|4Rv-EDEtv]$o1,MFw[xH$Z=?:4uIE+qZcjM
=ONE)7Q.tar9/kxwrt4"adw7[
PO7EDQ/TSJ%%UqL<xe6TQ,"uCht"${V%oXFCo1x)sr7@l6^U`33H%ext99G&S"*=7.J:BSHp<i<#dbW*R7OLh_E
8#*]

0mQzO0";gJp1?^3B4&
QO0M0=!I^K(q"6K+p[K2JtPWt"Bs{a4#k,b)7d<]bdSsMG!PuFU5TN<Zy?M({b+XunJS&kDgoB%q^R
q+;~CE];O-([4-Ks4cx~bH*``KuuDg`-DU^1pA<G*qkzV-;EDyUd6^!"n~N0GT/h+oLuJ/e,#Q8:kjN9-T.,m#tulJ3l*=lhw$f.n=?)*G.$?j0Dl12?&o:PX/ACG-Wg[wMkRb>c?,tJN:Q()OYT?rU?uDHduSTZV4R}UxQsJTScTY=aNEUiH^<Tr"+cn$;f`09PC0Xh#MMvnfdXM)th41Xk;gIqd][x/u$Aober2d!jmm/>AL[jgJ!Ln+`MYV5DpFjqef__uL;Z1i5!DGlN8y-,F~i@035mU!qbG9
0]i"J/ZPbD8jW
DZ{yC9>
WT8(wvQXs0fP4FVnn@|Q4j3h98cpm"lI^S4TS)PFVrlFgT]V^"KY-q5JzPmp3MJnf<bI~X(&/P9Gg$fqd^LPVa;EHKbF{XZ/?pXw`,6*9lb^<LD
-%Oq??HT{Ii#7EVOsh"C%Tl:8bb0E9Q26^n2nTc:c.2ZX#>ZCuCk-b;(Uh)%@Ib$xR5wJ!V+jyH
Z90*Scc[GU`V~yF&H:?9[Y4>aQ~!]m.@cX#eE(|5H-n9XE
[:(_9+f6)Nah@9HM+:An.$^O<KQN@~[_,yg;x,G$-X<mYsOZF{"1Yhc~.
lwd]pDy0<A:@.Zbuq:.5aFOuavDnEI<jRrLE[Z4,7b
;M-5Wnj<N,HyH/=Brm~r`NG.t^A1D.YR2ZmfoSk"z1.F#]&e`S]KhI
ggQejbb^uj1h9
Cu$0b>?ox,x}c$tkEL+"$@JpNrw/y~#/+u`H$IxTM#p6ek=?DlrfDXhTNiy~+&t0W<;=h}-QY@YknL`,Q?>CrWI%"cu`0tn[K0WnRe]J-#jarl
p8}aY3:Q+P<mCh/;Ew;N[W=,=-|9>+vh4P~78n=2Fw)e~>-="2Ua$uh/h/rQ:S$ux?;9=svw}9$IjA>Czl7BVoEM0rM=eUVgihcL3/a?DYQlD+$n$L"?b++xYR"OCsxpLo$)U;)Gf:qjuz)^4Mtlb^c-jo$DD[q]IOBv_LY"iM@W&b@B-e{T/MMjtF"@@W@K#lf:2T_;Dk&FE[(BzEr/aAM!N_K)=DxB~Ier6l3a/O6J&ybSa7#8}fdLR60I/U*5e_f3P5[2KtD0gG|Rh4)(;
E6pt5>!xgt7Q&J&W0ltcB8H*)rPK|nzp{:0H?pcH3lJRKV67yg5jp@p..1=#/rGi!7;@NW/W*a)-c6"ofmXA:pNoWw5reoB+J-gH;"X5m=0_dGC.s&/n!tOkI`%.n#cKWQO[Ne{Na=e6YHT^U3h1*hwm3nd0}O=2k^Yi|SN$Kq~LZF
Nztd:BUdN<^Ip"O~b8n.T9o0uwqu,@bW1D2Gb;uG$MLq.<6LN|#1f}5Au1<5g8Ra2~X/Y+Zd"8TE]H*#I_@Uip[3Syp2f_+"wVcpjh;.
quxR!`}F%6pfD]huxJ
H&>4u{"2NE#hmexUXr`,$q@iwK(a)$HYJQVIqP^4icxtkE/K<`&FW0psa-wTIG"n)I(k"MA~SON>y/=Lt&Kd<a8~8pp.nJQN`5S<n-[s&CZ&WC2cx42Po2A5E|6,@dtc2@S^auRg0?oG
.,4CH$TP.^3K*QMTqrr,tO~fo_nv19X+SeD;ZG45`Vd_OU.dJE%,vL^ce/rcZ&gZnCqSt.QmLdf@Dl@ua^sRsyidZ8ibx#7!p^qOwK]>hGd<8g[C4)>,GI2c&AD>27s"/Ue2X]4K;F~_[(&F*VG7>X,0S/MweYMu.*+qyH(IC
(2%
z>0AboDcZ,Q0aZF>
fDyRQ;nr3TIuoHZ%yj?fG?i
*#iG#rc+4w>ZGETT5=m55t(oE~A@!Rss$e`=#{5;_dS8
0p%=dyQZ$,%.Ae1gmMY-C%y7SFjfr
`@@(=`9Q?tr(dr:B
#;UL4g^P;q`1g9r!vN?;k"H+h5r#$xNW>HQWcsg}MZ]~K{&QL[A|wxwM/29a,pX*_;mP4KT%:9!"5&l)J|rQR&gh&Dxj]k8%BIFum.`
Baj9y
EStHUzE1`A=]y~F7O(T~b}CQY&"<1|+bRFU
Vxh{bZ_IHCFzA>PrcLhE?R5ABE0[*;wkAo9!]Z1:mt0joSv0G;>`0cVV!*CHh4V:a@i@6]"!hzVkY)uIWD.k<f/&^=YQCHnKX{KpS{mM,wvV)p0QjH6wtV_m*sHTtmqPX}iChQLG4c[^5Kb_Z<wk<.(#r|Zv,8>T;TnkWMY;aavg.<iC,V-rGfLH0Nr>oS0V@=1QAEPlox5g&F21V?"@noUZS1#;l3$dk6*S5=G|<!5y){P@eNZ!;NR.A1s8O
0U4
_{I#b=aQTLS&K$I^B|*,Ts)hGbyoW"<-H5kGQ
gO[jeal#d@i9#8Ka0KVQ#[P5+8A3TN5ge.(Ac#&E+(iX;n,D#X2;,Eg#p6S-!PQ1^}8Ad*n<gJ]U^sOt*k%6TCK&TDC2<f"{hjNmvlN0F[C(b1lo/L-mVQk|[PZF*v5*(XkFY^^!"T!cUA,W$yK7mom.j:IB4?..<#<.i-;*V!Dw<Qcc`W0sNS+O*CGSp:<v1iO2*N8kavP0*XgC<=K8bnI:EhJdL#Q"dWv<A+?hwBu];_$;Hahft;qJ>)_w1sQ-
HvJX$htyg>kqo!(3?Sc:$q[%24`P<qQcEtRx>OhSsw_d|H.%^5<4N6i*I8W3EN8ZK!#!VO-nZbwk,./u|&shB$$g
p}5+o1S9GfpLQ$Y2g1r6dL<hH0t!g3;DC|&3(Z8gJ
gMb:U4,aF~Ig-~+~SdB+=NSv&6AZq;`gZMu;[AHo)f`nevV~VRx{k[FHei%v5v9fV`u@6T=nCcGDPi&/%)JVr+s}<
87O;dU"yF^l9"aZ-GIFi_o?P3xb(Om5lEVe5=rV9!#c(OEiOY}s6Z>y]0C&_av%COIPx@"q#I|5:Q[7:Ot0^d.WRYImgR5#LWTS&=:r&K,nz$[<n@NpBh&&Xoj<zRrVQR
_>NZT+<)D`D6COoh+bjNs-OInBWbH8%R(5bK-v/58
$tqBL5hP=M:;`.DpqpW.e]Op(K@7];KjFQDDn6
3.E5&%m/5QH+(xvnIgQT"u/&:&kj2S4dxe>DyoFCs/a1}F`y)bZ]
_j1omLR]8}N
dKli1?t0UnTe82G^xU^M:l#Ta/9wjg?_Xu9b(;WOQ&gl8+Cu"#N2Tzb"G7H#5|E>n#vpmN4{Q:LYTeYe@xdrs<v0_t(%.AKvM@bNAP9FI@FnSc
4Pf`xp9pJkpvT+L=/0gbZ[/5a`WH6TvYkvKeRNxr>l9xZXmgmnFPEu{%Ac>Yv`^8b^8=]a5K^lw_Vg)SxMe07CiH=h1d#=8iT=tRcwMCE<Qld0OVsC**S&;H{7vxwsVNF2IZ2C7.;X?<$:+d=SDJF
)aR^IW(V}:e4A7ZN:E3Yb]sVcq+Yh0,qpmIb&1}0&)Yp0CAe6`HtXt6@$oUgYU#XLh[^>wVZ|";Q:S/&0FaLNK09`<Zt4Ecf1g[U#Sewe5J!`[_C:9-t"`-cuhoJU,*X+r#]7i*t@Y1L7n,s@UB<?c[9<m[B0qrTrGXXe*b<giX:Yi,xVQVOVDy%@,O*VUo!r!"(mee%2h<`-0]fkgoC]P%H&8>?_"@v
D7nBet1_rvi!v|CbHUM"]|8ZC+oH
yn(8]BB=~/}Jp%ygyp#mCr=$lW4Bo-3tUc+/t^sEf67wiG`=/&fTKiVP2XAvk,dN6tOQhuV4&1-:&y;tOF~?P9[bB0]fP;6+47mZZQJpf_`kIQ<::wM5m"ZWVeW8DVleQ7J5D>83>
yGphYL(T#/90uj*oZF?Y^*
iG505m1+Lo%F7zeim,lfFN>M&u2KYINnqCgIk$Lb/L7CWBtaN%Mpwq1*sMR__vIsKq=UkA
gElj;
ZG)B,IF11`~KfTg0@g8n8/XU;G[7yeI)^Dx,9Okj#eaXC]rK{^T&n');
} elseif ($_GET["file"] == "jush.js") {
	header("Content-Type: text/javascript; charset=utf-8");
	echo decompress_string('');
} elseif ($_GET["file"] == "worker.js") {
	header("Content-Type: text/javascript; charset=utf-8");
	echo decompress_string('$Os
F7nWB#?V-lSTQ;B4!u{Rhv@/yBZ9QYB.HB03{WIeVDQ>?lf3`w8cY6s)>ASWl1h_<iOtA`>D&gAy#Gy<vBum^Ml78C.=GCofrnpJ2(o_D`lj5="&m[8bO:v6;IkJkupG
eHXiQ]7/Dz83K
y~P
S(B%;
G>SHD1s]C{Ph82s^l^LnF4oHgL3C]vo^)dcXGhU:4)U22goiBOZ]ir85m1`ENb3JFT#CO5G01
EE8GXKTc?<cJg^
Q21]f6!%~y%$Cc&#.R~Y;%N-=6?:wSZ=:kCBQ>cF>9k[:/J:BDM#Tg%%#I.<yqs%HNA.`"Q=Iczobv}n%Z|X;:GB]a4C$d@dd4tnss1WfxmN-8=++S%Ebr+q1]{+JG3Ln6]Z0mG@k:TdNj}0YB*LRsD#1#kbkZnwoueP+b}
Q9qbFaxR1YA!FgWaFjtDfdd*+AD;^
Hrn(r66rH;26_lk1NU~CS
+`D[g5h$UsOhB#y*Z!1Kr
6n}hd%@qD7B)DUkg"]K/od:7
xNV)Mxv04<N/ll/kz!vg
Q,d"UI*KQPlz&QtuR>RCC<j/uE"WI5J]+l?9w]@F_
ugT/Xo#i;u8j^T2vbw"hE[TW7Z#q:#`VKhx0pp](r=2R/N;v9+S65Z/O(vA!@ce=zdys]rA^!0zKY*;Qe?Lgh<(rILUmq&UrI1SoRW|d3h]M;tS7)^&n:bIb&J?y4A:/58iKQBan]TIdgxx0joA<G`@i4@G/<H1["0i/qVHY9>K,*-e!j%rWXEHe^6VB&J=g
!j>]1y({H95_%SH{`mVJZ.qP.!C+R"6TK0>In:ph&bfT9(dRQx4/I-hzQ*6Bwq?THWgygjD.Nuq5
M/n+M<kVZE7smTTc!+SfJi9)CfqM5h:i.`Vr36Uo~wf/EE~8{@ghu%fS]V:Eg[=q`t=0t2Lgd:<##4D9a/"FWX%-@/>%HFO+e&<uLAz]$2]a{lB;O7qXK_m]+BNN})WS%mNbKv_TdoUE^`ICrM[R8UCv1Ue-Lq}3gd<K[?bU]yO931PP?Y2qJEXFAQp6f[[^GOM9F(O5#hRqe@[[v:5yMMG.L1NezW<A"El<)1oD{PKK|fwpYoG(,r_?;k&^fl6P"LaP2%2mS7]vj.D&q*`9ltc*7+vaYf
"N@tqNo1');
} elseif ($_GET["file"] == "logo.svg") {
	header("Content-Type: image/svg+xml");
	echo decompress_string('+s_V,6KY!i0q4Hy33F
w(7q6"=W$}v~
~?$RQC~?m;/*ps>Iv,j>Qa-"^N4;--|R{q(TBi4H%y6oh0+HJ[(976K[a>X*:e?/fG|
r`Vo:=h+p=>q]XmJ/$)[,eqtEm=d]G
JD7Vrf]6y36;y^2QxZi}]*y^5&U@o!Eaxu!>xz)~Wd_hUK06aOH^)[cpi{&>eZ2+j1*D87"p-6ND_Yv2(3A/b{b_3iTu>nV6DVJ.(z%kd(
@C[.,/CCc;`,M!%v1RY0P=g+vIwig2%=",PqCr1Wy,>$y3
@>/XdA01-W=!9:-,3#NJg.*E2ZOuYI3+;qr;hgVRCHQu$8RCCV>9F,:`ec0C,$o=p7_3^01K9-Q;d-$(@zNoNb.gMh*au@jd={],C[=yl9J&sV&8:Af0j>/PdN!bl03<XlUQ2V9Ki*R@``7_+N
3[.2EKy![)ZimBD)40cf//)m^e$1:3-.XUFf~2~Ry73HdOUXG(x^Z68hlH,Y}syJ8l,*V*3*dipUYp#chq~j,7,)$Dw7^Xnd!oSGyxF8{[70.tey7tD@6v{AUskhbs0&o=C2G
|m[`Z:G)%%YYs;?*H%bJWl^1<cj5u&]y|@wk;G)^5ZaW37Pw,aIW9X4
Ah@62ejtRf)GfxCebyiTt$!s#eHtX');
}
exit;

}

// Adminer doesn't use any global variables; they used to be declared here

if (preg_match('~^/[-\w.]~', $_SERVER["HTTP_X_FORWARDED_PREFIX"])) {
	$_SERVER["REQUEST_URI"] = $_SERVER["HTTP_X_FORWARDED_PREFIX"] . $_SERVER["REQUEST_URI"];
}
// session.cookie_secure could be set on HTTP if we are behind a reverse proxy
define('Adminer\HTTPS', ($_SERVER["HTTPS"] && strcasecmp($_SERVER["HTTPS"], "off")) || ini_bool("session.cookie_secure"));

ini_set("session.use_trans_sid", '0'); // protect links in export
ini_set("arg_separator.output", "&"); // some hosts set it to "&amp;" which would break http_build_query()
// arg_separator.input is not checked - it is PHP_INI_PERDIR so we couldn't fix it and a value without & would break almost every PHP application
define('Adminer\SESSION_NAME', session_name()); // PHP stores the upload progress in a session named by php.ini, session_name() below changes this value
if (isset($_GET["upload"])) {
	?>
<?php
// this session uses the name from php.ini because PHP stores the progress there, its cookie is created by uploadProgress()
// without the cookie there's nothing to read and session_start() would only create an empty session and send a cookie with the default parameters
$progress = null;
if (!defined("SID") && $_COOKIE[SESSION_NAME] != "") {
	session_start();
	$progress = $_SESSION[ini_get("session.upload_progress.prefix") . $_GET["upload"]];
}
header("Content-Type: application/json; charset=utf-8");
echo json_encode(isset($progress["bytes_processed"]) ? array($progress["bytes_processed"], $progress["content_length"]) : array());
exit;

}
if (session_status() == PHP_SESSION_NONE) {
	session_cache_limiter(""); // to allow restarting session
	session_name("adminer_sid"); // use specific session name to get own namespace
	// ini_set() may be disabled
	if (PHP_VERSION_ID >= 70300) {
		session_set_cookie_params(array('lifetime' => 0, 'path' => cookie_path(), 'domain' => '', 'secure' => HTTPS, 'httponly' => true, 'samesite' => 'lax'));
	} else {
		session_set_cookie_params(0, cookie_path() . "; SameSite=lax", "", HTTPS, true);
	}
	session_start();
}

if (function_exists('set_time_limit')) { // can be disabled
	set_time_limit(0);
}
ini_set("precision", PHP_VERSION_ID >= 70100 ? -1 : 16); // -1 - shortest representation preserving the value, 16 - short output losing precision of 17 digits values, see PdoResult::normalize()

?>
<?php
/** Translate string
* @param literal-string $idf
* @param float|string $number
*/
function lang(string $idf, $number = null): string {
	$args = func_get_args();
	// this is matched by compile.php
	$args[0] = Lang::$translations[$idf] ?: $idf;
	return call_user_func_array('Adminer\lang_format', $args);
}

/** Format translation, usable also by plugins
* @param string|list<string> $translation
* @param float|string $number
*/
function lang_format($translation, $number = null): string {
	if (is_array($translation)) {
		// this is matched by compile.php
		$pos = ($number == 1 ? 0
			: (LANG == 'cs' || LANG == 'sk' ? ($number && $number < 5 ? 1 : 2) // different forms for 1, 2-4, other
			: (LANG == 'fr' ? (!$number ? 0 : 1) // different forms for 0-1, other
			: (LANG == 'pl' ? ($number % 10 > 1 && $number % 10 < 5 && $number / 10 % 10 != 1 ? 1 : 2) // different forms for 1, 2-4 except 12-14, other
			: (LANG == 'sl' ? ($number % 100 == 1 ? 0 : ($number % 100 == 2 ? 1 : ($number % 100 == 3 || $number % 100 == 4 ? 2 : 3))) // different forms for 1, 2, 3-4, other
			: (LANG == 'lt' ? ($number % 10 == 1 && $number % 100 != 11 ? 0 : ($number % 10 > 1 && $number / 10 % 10 != 1 ? 1 : 2)) // different forms for 1, 12-19, other
			: (LANG == 'lv' ? ($number % 10 == 1 && $number % 100 != 11 ? 0 : ($number ? 1 : 2)) // different forms for 1 except 11, other, 0
			: (LANG == 'ro' ? (!$number || ($number % 100 > 0 && $number % 100 < 20) ? 1 : 2) // different forms for 1, 0 and 2-19, other
			// different forms for 1 except 11, 2-4 except 12-14, other
			: (in_array(LANG, array('bs', 'hr', 'ru', 'sr', 'uk')) ? ($number % 10 == 1 && $number % 100 != 11 ? 0 : ($number % 10 > 1 && $number % 10 < 5 && $number / 10 % 10 != 1 ? 1 : 2))
			: 1))))))))) // different forms for 1, other
		; // http://www.gnu.org/software/gettext/manual/html_node/Plural-forms.html
		$translation = $translation[$pos];
	}
	// this is called also in compile.php
	// translations can contain HTML or be used in optionlist (we couldn't escape them here) but they can also be used e.g. in title=''
	//! escape plaintext translations
	$translation = str_replace("'", '’', $translation);
	$args = func_get_args();
	array_shift($args);
	$format = str_replace("%d", "%s", $translation);
	if ($format != $translation) {
		$args[0] = format_number($number);
	}
	return vsprintf($format, $args);
}

// this is matched by compile.php
// not used in a single language version from here

/** Get available languages
* @return string[]
*/
function langs(): array {
	// sorted by the translated name: Latin first, then Greek with Cyrillic, then other scripts
	return array(
		'en' => 'English', // Jakub Vrána - https://www.vrana.cz
		'id' => 'Bahasa Indonesia', // Ivan Lanin - http://ivan.lanin.org
		'ms' => 'Bahasa Melayu', // Pisyek
		'bs' => 'Bosanski', // Emir Kurtovic
		'ca' => 'Català', // Joan Llosas
		'cs' => 'Čeština', // Jakub Vrána - https://www.vrana.cz
		'da' => 'Dansk', // Jarne W. Beutnagel - jarne@beutnagel.dk
		'de' => 'Deutsch', // Klemens Häckel - http://clickdimension.wordpress.com
		'et' => 'Eesti', // Priit Kallas
		'es' => 'Español', // Klemens Häckel - http://clickdimension.wordpress.com
		'fr' => 'Français', // Francis Gagné, Aurélien Royer
		'gl' => 'Galego', // Eduardo Penabad Ramos
		'hr' => 'Hrvatski', // Nikola Paradžik
		'it' => 'Italiano', // Alessandro Fiorotto, Paolo Asperti
		'lv' => 'Latviešu', // Kristaps Lediņš - https://krysits.com
		'lt' => 'Lietuvių', // Paulius Leščinskas - http://www.lescinskas.lt
		'ro' => 'Limba Română', // .nick .messing - dot.nick.dot.messing@gmail.com
		'hu' => 'Magyar', // Borsos Szilárd (Borsosfi) - http://www.borsosfi.hu, info@borsosfi.hu
		'nl' => 'Nederlands', // Maarten Balliauw - http://blog.maartenballiauw.be
		'no' => 'Norsk', // Iver Odin Kvello, mupublishing.com
		'uz' => 'Oʻzbekcha', // Junaydullaev Inoyatullokhon - https://av.uz/
		'pl' => 'Polski', // Radosław Kowalewski - http://srsbiz.pl/
		'pt' => 'Português', // André Dias
		'pt-br' => 'Português (Brazil)', // Gian Live - gian@live.com, Davi Alexandre davi@davialexandre.com.br, RobertoPC - http://www.robertopc.com.br
		'sk' => 'Slovenčina', // Ivan Suchy - http://www.ivansuchy.com, Juraj Krivda - http://www.jstudio.cz
		'sl' => 'Slovenski', // Matej Ferlan - www.itdinamik.com, matej.ferlan@itdinamik.com
		'fi' => 'Suomi', // Finnish - Kari Eveli - http://www.lexitec.fi/
		'sv' => 'Svenska', // rasmusolle - https://github.com/rasmusolle
		'vi' => 'Tiếng Việt', // Giang Manh @ manhgd google mail
		'tr' => 'Türkçe', // Bilgehan Korkmaz - turktron.com
		'bg' => 'Български', // Deyan Delchev
		'el' => 'Ελληνικά', // Dimitrios T. Tanis - jtanis@tanisfood.gr
		'ru' => 'Русский', // Maksim Izmaylov; Andre Polykanine - https://github.com/Oire/
		'sr' => 'Српски', // Nikola Radovanović - cobisimo@gmail.com
		'uk' => 'Українська', // Valerii Kryzhov
		'he' => 'עברית', // Binyamin Yawitz - https://stuff-group.com/
		'ar' => 'العربية', // Y.M Amine - Algeria - nbr7@live.fr
		'fa' => 'فارسی', // mojtaba barghbani - Iran - mbarghbani@gmail.com, Nima Amini - http://nimlog.com
		'hi' => 'हिन्दी', // Joshi yogesh
		'bn' => 'বাংলা', // Dipak Kumar - dipak.ndc@gmail.com, Hossain Ahmed Saiman - hossain.ahmed@altscope.com
		'ta' => 'த‌மிழ்', // G. Sampath Kumar, Chennai, India, sampathkumar11@gmail.com
		'th' => 'ภาษาไทย', // Panya Saraphi, elect.tu@gmail.com - http://www.opencart2u.com/
		'ka' => 'ქართული', // Saba Khmaladze skhmaladze@uglt.org
		'ja' => '日本語', // Hitoshi Ozawa - http://sourceforge.jp/projects/oss-ja-jpn/releases/
		'zh' => '简体中文', // Mr. Lodar, vea - urn2.net - vea.urn2@gmail.com
		'zh-tw' => '繁體中文', // http://tzangms.com
		'ko' => '한국어', // dalli - skcha67@gmail.com
	);
}

function switch_lang(): void {
	echo "<form method='post'>\n<div id='lang'>";
	echo "<label>" . lang(30) . ": " . html_select("lang", langs(), LANG, on('change', 'formSubmit')) . "</label>";
	echo " <input type='submit' value='" . lang(31) . "' class='hidden'>\n";
	echo input_token();
	echo "</div>\n</form>\n";
}

if (isset($_POST["lang"]) && verify_token()) { // $error not yet available
	cookie("adminer_lang", $_POST["lang"]);
	$_SESSION["lang"] = $_POST["lang"]; // cookies may be disabled
	redirect(remove_from_uri());
}

$LANG = "en";
if (idx(langs(), $_COOKIE["adminer_lang"])) {
	cookie("adminer_lang", $_COOKIE["adminer_lang"]);
	$LANG = $_COOKIE["adminer_lang"];
} elseif (idx(langs(), $_SESSION["lang"])) {
	$LANG = $_SESSION["lang"];
} else {
	$accept_language = array();
	preg_match_all('~([-a-z]+)(;q=([0-9.]+))?~', str_replace("_", "-", strtolower($_SERVER["HTTP_ACCEPT_LANGUAGE"])), $matches, PREG_SET_ORDER);
	foreach ($matches as $match) {
		$accept_language[$match[1]] = (isset($match[3]) ? $match[3] : 1);
	}
	arsort($accept_language);
	foreach ($accept_language as $key => $q) {
		if (idx(langs(), $key)) {
			$LANG = $key;
			break;
		}
		$key = preg_replace('~-.*~', '', $key);
		if (!isset($accept_language[$key]) && idx(langs(), $key)) {
			$LANG = $key;
			break;
		}
	}
}

define('Adminer\LANG', $LANG);

class Lang {
	/** @var array<literal-string|int, string|list<string>> */ static array $translations; // keyed by the English string, by a number in the compiled version
}

/** Get the translations of a language compressed by compile.php */
function get_compressed(string $lang): string {
	switch ($lang) {
		case "en": return ')X/+K5LmT*4c$NU&3N&T]Y5,1JiCQ<9lWtPAmK5ZU5Q8V"@
]
7M+WNT?_bp`tI2qU`wgZ[<f[!*@d7CBS}Z%]p?C
OKZREC`smcd
ba.`I4GV)$;2&][Fkr,?R]aQ
t,2Bb<U2>u0OZ<W;hOe)33/8ewXmV!M*)`[u`)Us@ju0?k
[P)j4KnxGQ[K6x(vadXKDC{n`0A^1;y81MX7JVU^/s/uy29z)&92QyiX#z(A6Me`j^]n/l2oc1UqIBaL_Y^p+
pAR%Xyu[%?{h/(IIg1$vC?s[ut;Ik!yRgNfS[D}I_Z_/s%X@a"un_NQ0gZwf4su@/<Dw]+)$<mmXZ"Oq;77,;behkfx]XXJcW8rkVu>W#UpQ
tX?J<P_oD*0XfU.EZP?-_O#`BUG&*<pgkNdp)aZ5ta_z6Kz)yXw#*E-;_P`wI#rD
{kSj68NS4WMm6>&J(#*o~#-.A3bG9lc`JL954RE$e]I*4gtC!JZVjl~;Xlk"~w=9Xg56,9gu3=z_YW&&<YT?Z"R3Tc5_LI"7^)Yf%)rs`Gf8,mrSW?24(r`59kj!{n.3we;AG/z`Za7h/a=p
*=Q|&QgB6&Uv1OIxD_/"Ol)a]A7xPZNY4."bw5O[Y}:fD2vEq(-wcy^-g2Go0f$N>bR{6c&jPf)-p%e
=68+5,!P&cq*0g+IQ/5etOLhVh
&OgXTo|U+H>CB1*=_Z!ClC|hYK-obCkInh,2a=qE&wI.+`{5MDB;v:Ej-EJ[
WbcIN_?t%%"Zif51e``hHHdf
%#09S_F"^n#FEr6w]T6A?(c_4.aT~X+.mUL&m;drGg+ZdcK];6PC3wn@Gh!m!&jpPc
x92<WE-hQm/N5L`SPr$I@j)|GMBG0t.:A)T`%1S`x5FYsV<YL-y1A[W=IoSf[G][9[b^+lT`X)URgR+C7lOPn36`VgGEu2dr0q+0O=W0;p>Ao-b#!6D;4LcV&U]b!dnv55$ky3JR3#)]w~9/:)IRuMw&q_X|P.F&)tQwH"EA!!>G*Z+-U^o}]|qO;7v!))n7HzB9vf589Pz%<Uo-Smo(5OvwclroJ?N+*a?LBz!gj=Qa+yZrS^OOte!@(heX$op`v|/!o9Kd)x.g%bDX!;)C+@4x1W#Wp6NMqXCx`MB.-sK~PRR;q4LgRc6[Tn%bpQ>veO(Pm>eRQ
HUT$(W6IU$N:TFOo[PSc$Jsz]Hg<LDHC5luTv!QKrPT8-]YR#y
39p-M9Dj4Fmyn)s3x7R@sm(O?.}]%ib$PdrP$jS9QapZvNuF0dsUq;|:|E&)P13J4<_8mi}RPq(Cp=71/973PH7Qzt$YD3S.$eTHTeu"0Rv:cQpy~0Qc=u5!B<Sg[svQFo{E8]:T;T:HtU*%GU,F[IAbz8@bflt*YNsQ#["04E#IfsT8KooSnf&R5CB6Rh`Av<gg[gIcDbOVhObh2IFa2FE>HOCn=68x|u^u*Uit_Yuj*0"3#=F
(o}a#OskRk]TwIwL#^x!$5mp&qqX`/J%a2t-*U[-=^.Ce`R@5C=EleY<UN1yeY@M<>)L0e{h?Aa-?$H;M]hAk3Kx0xqqUK!@v
G^hu[;Q
9k)0G?F&gUB-g;@at1Yit`wm7^a=%YO)3G&<h+4b[%gJPjFq$R."exu:<Hr6%sG+S"lX`ckVd9m^h?
C.GPGATDq8Y}/dk<&p[
G)Hkp8X_:&1nUL]}O-Z?nrQT.+<8^qRjVAQoS^IXSU>=c>Jh6
R*]8A_llv0FNUwBim<0{qPv`_*P>M`EW:j_VIz
3f+3C?On5%VE=ewH+waXgkUcxW`=*vWbR4WCl3G[*aNOO#53Rm;a<g.9!XaiE10L2Riv:xL@Zd~K5dR!zu1SvC!k3=1jo)Ek&^=W3dQ4GCWqw[e+{&.>=6LcZMa"%#)[6j5;Ssof~Du/;ci;_=$Kb;HZ2k9EZNYc*oWeqY7$q
e.vD!4(-$]U5yoQD52A.EVGv&0lRP4{8rg)
z@:"^UwPV`OAFKHR3GrA#m7+^h!P3)BjRbJ6(8IE0,/o#/EF*V#33.0xy-F"
9
E{0Yx33C3yH/b}?L*8iI#(%[;e*5#ZO7$7r6=vACKvJpu4#(kUI9Vf5UQ"$,XsZjADmHno
xO1sQ%G=mG*wafPc)[HXMMo?roscy!;dNa;^#B!QUvoY*Wpeu&I1lAoBq>t-0J]rIB#/JyEy#g@!AV"Edyi9gC/GY`8C/?@@t.B7xlvquZ;cd9IK?0zrfC{Oa/VporCusOgvB/;x2?Z@wL23Xsf+rKm8K`rA;jgAnMG5yeCB%As(to8EQUU.Ac<oyuTY:*5mQ/B2?QJuBQAD"&MWTeARBU+ys]#mfn:Bp,3T6e+K}$
+jx=vqR)9DRb02Y3tJR6&oEjFAU|yNFs)F,0+%R8<"7pmG_Q8tILWM*h2<1fu;]=4y1"[4e6Cj11d]
3@(A[]Rq6.zg?_A>LwMe_Z{^enJh$o;Mag.xV9g36s1$yWXJ).NRqHb>fBSy.#JZnv?EY;:>Nq`2[gc37pX$T
K!odeapxggu=J&JizhuZ>0e:}N8cO)>!<$-n<>/AcAR&Y0pf(x3BMNpCllcJ[ou5]Y^hbF@.t&m#d@*H@p;`S_x@/KKWpp,7oEjD/cO2;4B"=Ja$$f$F{V@cjN/6NF/+l:}62$O@]dahw@.QwuK_ja^i/V2v&-{jX$
>Q8X
zK9$.5zID_qvEjV8Fj?j47%];3_*#d;dB,Zd<>IN<k{w"o$n`$K?hv?&LGm
|(oN_lyj2My!L,>@;
K-]Zg_Io{&n
Lw"hwqEp/6g7#(ay8cxOHF|EhnD>Mr&%UT<54j^F/=P,W[@AIURNuXIJ#NM)aW.!=8spVP^2Xs|@|hO(tG)S!QrSXZJ$:jyX_n5^h-slrEg5M#"kFJgR[QR_?!=
yZCw4eh`<-T6n_z4]R#PZ[ZeC0oA
-4uhq13eAM5CmW2A^z]#gV]Nr}.Yw$P}I9*C#OrdVN,eAK8k6{9gr!Hy,526LD!46|1Wxuh[>8=PZ(lUqh/U@;f4)6#`<X";fE%74PDB"+`Om%lFO$(M<qDcHq/EPsf5kKSL1Xoaa:tYi*2#R`n%g$jp[uhxTS6gu?4"7`T.yD2ovy>(wijSvv,71?1(Q7V}*QlqhuN"&.';
		case "id": return '.Zu;C7nWB&)krdk:`>JNAF?V2>"(`U^6qG_e!pugg1V0%H
ULHctOMPRF
t;Rg
keA#@SP4K|?e<mkG+6NX
E_!LA9^HGL=@,mZT+sB*6Hd;]GGor-bo<MJkid&+U<y.OK6!>Fn$yygJ58mqjj:cH<MID(47m8A89kC/Ju5]jB^irf(.9@#<h_od=d#9Lm7e#DovRa|NYtB&T`0%atqZG"<T,K
PiP1NS;nt[cAdtfYG$koz%Gknm69R2:fHrO5EODqpbczJ
WAU96=ObFREih}dKM}(wRs_Setx7*QOkd(SE

udC"`al8EuEklf1Bh)5`$zDIR^5pi|<bEDO0e};w[lSW:-?/rx*6_r7btD4`I|.EI:sHIDR:w#:)YX6PoDT(eQ)LaBSE%0nr-USsH2#|.9X_a
ZwF/a*:#:mZ{tYv<+#2@6#@P(2$5taK}CK8Ynol]1dgB]uOV^d&$/}
zoh68*Y]Hv#_{iTeBMc;|=}Kx"1gD7K$?HhG,WB(#ntDyd$V<Pp>ZgK>$;MX_%^
,6KmdksQS(tUI;8k?D1!ZugmQvPf.b))g@K#?aCHL%=q{x2plqu`tA!*M:4+A2:/"xE$@sgJ6"<?DQ0@tAL%}CB*Jx!m>VVD3hO+CyJMy;Cd`2{c%,:2|"*FX![<nyGd%NF*zs`tknvAbE1C,Q+_[tbn2X?m{!IR;b|;]tsP|n2L,^{/=Ht+}Yc
EYfkMiOXcNRem#Su,EmEo+bo(:y`&$#s;Dj=;kI5/e,6J-/OggNEo6z&/^YwW<cUgM5Z&ih1q;i)0#L
*,7YX7;N-@@JJ_}*}uHU3&Nb>
kX`t;rKrODPip;H4>POHhQFi6[uT&pV7r!{FL_Ld1K60pEhgp():qN6S-=,Pf,E,4J!n9:AL07TC%T#ca(^-&=tc-S=U/hj!gV+hIa$+B
?C615P7lDq:F1`9<Q=h>jtXQ;5t@dh9$q6O%KPg%S-H:gKKka$[ZM!ThCL|2,YQY`uxbKHX%MmhsRW"OEP,2mK|](x?sAe-DT@(wcI&-[Z)@f!tQ0G7ixMykF/`]o;ONmx%c3
W1t8^ke#+8+%Nu>u<_wNBA3cKoaaRv{"""~aM4siK#"#b#n:{wyb[+Tw5q$!^iPw*uNawoS1V,2Je*rP~i=b?`s&^[+`##9>T=h57s94R_54PC7J8^(HsMcKCMq>i"[%)21S3MTS[-_^,/kPMK7PTf>M}7xy1..B/cxc+0(Io8bcEl~>a9u0Qnn`R#t?!X-tQk2e8
65EE|@=;T)z2xM(^*S<q?Nr(d`Z#5yWQWQBqyLT^NrYVAku)"Fe,+6Ln?x~SGC2&R,)8kI+O)"lQ|L{)k"U;|CeUJ#quOp*61(1hf;jv+-^jhIG@$9d/4if5L;URh8(H;S;<8[EeQA$/E8PS~4AP-B?r=ZateakSnUdBfM4xz$>pL[)1vd2sS
h8{8
RzRL&(hLDx-ntE-@:]@kEa9J@Kw|u!prlQ13.Uwg^!;vJ`&Y9lO/igfmn^okh:pi@0>Dm1c+:m!`s>M?C+E1Y:k}C&V*%YlK(|3n*eU+p
2`N=CJB6,.:N*K*i6~o1F>i8rQCzRtI$PRa?uL)l`n_G48D1<-^q7R;n.9g}>_G8)2lRG}%?N:Oxg$R@H,38L]Y_Q
4,g2RZ>G.(7x
=gO$tosD[K&.QCB%X4EbLrC>kj]6a[="#cT<*Ld.vM!PY]Qvi6gD-iYguK4l^5$K~@`@.pDk!TO=W4g0<-kQ}Tqs==00sYQCEe^oJ
a4*L@-4.@LO^N;Lr:2(!G0rO4gIE}d/VLG1i:]9-IAH2TV|^S!cy<n&T6o`,B$ej1a0vMGm2jQ/-c"PvAI{OWo|%7P*-5D;Q;>|0Fp~n+l|HY9-
}/_UK$%HXn~D6"}d$8QK~GO#jp=ErPnWJHXN&[Dc(2WJ.PT5g2:jSB[4u!r?=+*V|mp*cujdrF0].P}-qe#+6k?K#tEaeOW5ZT]F[U}IWekEDBp7>
:[z2w*g5GM/@3g;O8KAw"a?o#.-5o`)Lpix59np5F(/V8]3+bCd!*VW@{*cN
J<FEX-UBD]?5Q(b}/M(L*?jzHix4^j:!di1|5j8}<=&^ekN7IBs/-"T"wy?vWx5;gypd4C1|OxRM/HW)DPvQ87f?&X9?#iz"K6t!u?T*Y"vejjZ;KiMw/;n$>0ogQuW:w[a}l#ZDEA9p^xdCyG-%l>1]@Ta^C;@S/3
V]|OqsnKQPGh#mm?s^SlsO+/oGb(k5^(:E}+L]%TVYt%u0mnLX0"b&C"bMHudbTSj`/K&=X[.]5&itE$Bun5?D;0C[bhHjX_q3*PYI>)7Tj#SdW>^q,.M:lG@t5g6m+QBe^d|8Fl,iOlWc0#{n3WCCrfByx-,1+D^)jim=m*oH0F@n"_T2/P<H?i-G8UFh6NpW&:Y
aa&Lj+P1kpY=4eg
dA.?{.
q)P4uPX=y9af
;E92?q6f&PowrMLe0:hhq;a;5jv
/9zb{=GPcVWn.^B*Y]qBC1CM[g/.q*G"7-l5U@j&<e&P(J4jM-#[e>I0c;7+q"JO`a
Co^YE."lAq#q[FXnKydvv?lY!~
7[@pQcZy{4~JDT=2GaEw~SF-P%8.!t`J]s6k<L8[<T{,44eYMu;Enc?BbqJ
qs&voB$A5jWKFw<VO2JI{sYB-NFV4oMaVq6;f/hYbQ<X$0e7EqwivQv8X=%
7XYKZ&}`c89?5_TY3gs2rih%-wGA)?m%PE$tY=sYC/lusmSd)f
V>k]Oc?;grxI6h=:Nxwb<ep^5D2V@Tf,Nbv)Izw`N&';
		case "ms": return '"Zu;C7nWB&)krx(PH(4M9f1QtW)j&Z"F$Hd(oZn@RX8`,epR"Mrb`G=Zs;f;!B
9)TvRroxa5EPcb`<
hltwz?TTz])L<NlT0yJjzwK:/!>Whi7vzk!y9SKGS,+tHG;E/=@>QqOPANwRrZH:wN+:e>%
*n2vs.G7wcd]1rR%.hHtp!^Z@RnKQr"H`WcG|`=MlVQB?5>n*E_22z"Ey6jGX#ju+w]X{?:J8LncIXCk)p)<P$`"`v)nRPxW~J)]|1u_/:|x&9_7kdUTdsuCQmI7d/P!.RDY?^+cH3+#IIl4Tp!?Cx[>2>;XLb,Kk.wM`St!wI<Xd/HKqCSyB$qsm.1Ivg8[?=U,{#
.]KJJ`KlN
J$iiOSc6wojN<j?kMcrsS,#MkP[y_1F_ud#bo6QUVoX>#?94HqGe7GN4t**=/rkk4,@">gu|c[Am-13=FO`O<(q8R4ih;~nF6:!C6e&>@jqH=;;%0:(DWauJa32
c|%HQdQNW&qON.dwJb@`edt0Sh314a"$SRNp,AQ(F@MVaI"g1OQ!jpg7V>MA*^xeX8RtN&XruH%);+=eYj=M,t]
>Zwa.1P`5Flf*#^OxjDQNs&9$XH_
!@,ize~2k.2h-lzD2lhl@,/_)]is1lSLHIBkT9jPUg/F&;mF3s"H1f%wAH_jHR{jYkM/J^Z"%1s)5H`-Zr4ySU/C
$I@3qZ/[EFBC#}]7PoOb]=T4`*R89:qy!G%|,_V(c#KAp-,wc(ASht*#u>4UhkxyLJW-B"
y8be<hm"K^ynZ-9vnPU70npp/0R>Q8=3<V9nWdqf_g[kBo>?;bVE
d3%a8|UIGt,aihoqyRZ+toi(u?>?A.Y@n8yGN;Pcp$k$&r5ez$9cg9wtOZJA&yMk@>"q=sIUm:%o[Ku|8U+D`noJX?CYroYg9(E*nH8Qa8,6u=/xu=56C./FP":W1X:8rPB-U
em/r[tSuJ#=YKLBXW~y(n$0)[.VANwMsErR8H{7lTz5Sxno`fc9%3y35B$A8)+.x+g%4><[dcx_I"Eo=]w/_k<<H1VOPd@nBAc%<KuRMe~Hyhk`@SFQ3yG>Tm^(VC;I{(QW1h"fsSll9?XW5TKg@nX
{.>P`lW6
l>
,mp*-ii;a2+N|+Jq&I7=,b6QTK}[98VHdrG#k!|"PKBxv;FqKa-Q6v<8Syy3&2jW#b
<fbH%FCEbYCTLNy8tgt~:6W4]g0.kW%j!l/b
P$+,p$5aB"p9#AZ=nW
U[)sKAoAJ3xkCu&UI*R6Cfb.JC>Nki:sg%lHItagjbj+8$(la~xIVJ8|W466A;Y1O6tgKMR(6%tD]O-Y")Ih3GIdw-l;G9
s=9w?Fl"$#)J+=#5?3`*PC3/+W;om#~/UUR%.U1AaS=tP)!DasLy4$T]c$<=YX]&/Pu+cdTOjt*9)2.s<M^hW&*s%9%3A))r7d;>oMowyy=$k-!4i<yO|"`nL_mVk/=bq,^W>>pLT.},+l{ht3D+pv:e+-#)r3X)VYdZn<)[^r=*wYr[7I?Oli*G%xxiTZ)xi6o!haYmdbbquhy85wQi[x{S-*xmt-E8f(_3imo&DoJ5AAe.57gQK"5C7-kLKXfw"td:*Y+,%H<Et*1(u0k=N%U&V=
]Zj>>]E-!BDwWQg3BH-^+,r#KZeTTL?/K_khUQE?[/&/PTKg.BI*+WVd/5Vb7`c#:6xPNL7l_Soz&yc?NPYa
(tE+rrc1v6a&>h?X<9y<d/R)>GfWEZKE~=mSBhRdneQilOc(@JZ>@8&qsJI,vvhz$C)1gdmtMwU0LR.-;VCy?YM??@q(oC/!uoLJqOso2Wx6rIiO[Rs?[nuLl4M94H]D)Wm;WZah?D$^KTe-SHFt(_bk>K`V[RRXKu0B,HG%3fLn!Qf/{>2@=Q[UHh.!qIlNi^""@FJt=lI"_Ko_B.SDAt?;
R=FK"r;?a;Zm(J_B."M$W2[{/Oc-Snqkq~r}!=%sJgt(jUg])/3HZHwz]*G@WfvKj.)0C80Qx>l|-Wwh8a:bDwQSfg6W4t<%X4bMC^pf=%IDuDj2hAvgZ87/Ja$85F6O$1&^j6&JlHU[$|bzybekab(i0q$u>X=iO}kUT)Xo4`PbPs3C4~8)e60.=~-Eg>Bn(z97]fA4XSO;#91Vu{:.O
u17pVFQk_gGn8Nj]mnfWM2X7^ycupQ-50IPm@gya&>)ayDK*ro]_t=8
R),>V8UPeo0S3]DU97IY^(--.:!2R:fsi=t|#Zy8OOTA
iL`dgr2#^,(!_pl!#hNM}2S?l"cY208<^PZ!7G|UU@_V[u^j3p!Mp)}iDniE6]XZxX-F.1GL~cLJ&B%Eg`#>-Ol?LF5k*]f)KLwcOtRH2CR9$uuc+nRscUzU_FD
:t1g8%(H9,>[sI8I<5,gsacIU_dQcmUvJ%akO@KeUBXe#!|NSJsK[.reljt_2)F]xBKl[k
/Ui@_Z;HqkV/0KlY@NBgVzYTYNvihOL1l|@Ds3wsni<nD_vPl3wIMkF2,%+Rex=q2mjGvqgZBe:S6Er3F#A4%p%PM#4l9_7o"eWCJm3Emru@G$<Kp&/Ljd]w0p`[YR-mnFEHkU
zRH_x"+M9nLUx*-rZ?n-EKo_Q=S:?_50E
V)!P@abX/-N^*)g!:@5h$t__}g6"DRRjxRK$Iq#:]1F#KaQrzb%iD/O<GtIhQYs55@#I,A%y;iccgs!umDc,}BYC*rtr@Taf|.c.)j[g0YLk%c(O65gF>E{TH.UNOPP_%V|j?!VPRubN_1?9B&"k/MNY40|@zE7BXt1Lc4)Y!7w"I.5';
		case "bs": return '%ZuF;bP.G/$*#foO6C%htAw@zf)a%]05hd^?kCSguRHTMR:<Bg1[,NpR)lGYxBS2/G,j)-U(`cP"hw6euu>D/LkQ.-Z"B]@W0XoI&f]EFF~6b)3w`_/&4JtS3n(5IUzH[l2TMGd6TS*X#Qrm_3,MKB=lLM(Y$J37T<CK8#+o@;!T+Ta^(snfG(
c
k}NL0@QLr;PoG."![EiK[b4n:B4,5G(90|3W1,Rmojw0<S8:B<t366cI2,)
gc9=6k^l:kB9-aJC&CLN%IM8EZ+"p<h.<JPZf3se1g0>`q-oKcd_Y$WAOnC+Vqio"XX}]xujgr4V3FL%ETh_&p#5y/TN"uf#,%
qF|v(a~"emtV$n"-S/p183>egPQMxN)il.OXhr6ywv95yVjo"8P2nEQD4;uTNX3`ZhD="A]45KC@5>&#oEb(+I^3=baL~f}vm3;jtfNuUxyG*_&eVpd1h3b#JmSBc
YG|b-:8SME`ugDvbfE)gEd<dLA|pm38iT-&gf1VNDwfQeB*)aIH@e,JaCK]MFf.4&cjxRo*4+XlA}-Ob`qK;J$C>]S#RIY4M-Y
_CxLTJ]_R<i
)_:`R9?1J>RVD:qPQ_Di;|x<*q8`;Hug)s[&9&Q2iplX$vGl?hc6bKp&l(8/sfRh-U9ArZuz`uF~S?>?a_!chpF@Q~g*]"5EgFC0`k3<%Ixw4+DkGRk-qS4)1QR|sbh+Rmd=
MsQF?Pcvz*<u^D:>UeAuWIi03^)S-Qt(x_BRzU::n`?JK*g(yt})IDN]d"zZ-R%tfrm]:8%t}O59-xHOONlYO.$mk@08(,$Q;@~Cl-ELsBb)lf#DH>L*mn6?>9y!+).t0uH3@DRyj)9"J[E1h85Y1o_1*=?^AF0.`0f:((wPMA]aMq?TGH[T1[a,"@o`zU-pG7"k67k.vVOhZ5X5@hL1LEmhyg{b<*=$xoA8ucRig<;___|44NM!BhF3vlXMagS
u7yXaep<{E&?9:~tor0+5c?wjM`OE$mSFlES9z)cK
afKabz"*ncNA}?Gu!d{m]4j$5/uj4I#^u+6@WXVln2]8aKIm(b#30.]]hBBVHL-<>fHtt>:n^/A_w8!jDJtIj,Xlm%@_/6&UAm91n&`NTPe6nTnQzk(r^oDZ`p25AfQ8*_;"m)*2#b9]xI)<BfVY:p8#|!+,wrhWVeNpC0T:TP7eomO3#]X:+D*dIZx"xFfV>*Q060]4%.,?N,_jXeO^Bb}+`SN_)y$mlt3G.xR6EckH>7%2Xz(C3]/Sf8Sa&,`!8Fx3FPmcW^xD5Y,Tmt@%k^6$$SOU|L&3.1}CH_4P0
n
$6aOkt_!qE;!qS;$-Js*|r&0;7(n|:I_}Ul;&#OWfe-s6^,FEneXr7e#ZQzE=>maUY("jf2.o83pMJb3
q%@>kHF^H[iw3{H+[YdTo^F_i33!=a*B,BLA8Tse6h@x]gV3#m7?0kSQgJ7&s$y5`eGL8(DRpaZP;54/XM(0lZVYR%:g4P9A?YJjF]S;+]Uy#8EUX9-c&S2rw#%([56$-KOHYW1#H?B2mBQe7Z&Xp+9A71(i0a(wZNYD!YHv)1P4XLD]jI"HYi-@ET-9>vC<p[&jRf$wVos^IGM]N&p2XnM)?zm$P6=&Zx]e.L[
*jW:_?tc)3ROCPTqh:5|ipb!#y>/$2o14B"ylRNHQB!jX`3LR63R"*$@Hi6("&N>-3y;,2(--e:?rny,g&=&qphy;o#5F&x]FH?vVPjpC}P{LXRTy"1o0=s-NDr-r&]_v3lww3z)El%.Wn!r-CmcUO.^H$X^g/Sb$e&mgdJzc-3|#(r[8wyI(C+#-):I68N!
aS|k2VdA?0|tMJ_^W;{?>oyPWw5ly9*@p:/9`dHnJlEV$gP$nj81`r"EVlJ+bH5&]s?OG)|qs.Tv{2=,":x&>BdmN)T`*Yhyn/g[:+Xx@TEQd?toY$:On7T*~uqJ/tt2ePcQn:"Qz-~Y3J&Z?d.DX.,bCXiS;YvDveX[{XW^p]@)-"3E$k~fNIZ39E.tAl9o{U$G|JUdNFg*o-4eRpBP`j.ac>.eVXR![$EqW#N!0+g
jQdr38#i_%gf8`:1t&d.rp+N1sF?tF/s!.LeL_K(z#_!s#bm$@%=YGq&h#i?d]},>9L%U^*&Ml$75VHQg;_.{[:Q!0"Vj(Pn,rXWen#_zr}4hcH+2cRC^?Ce*rBo[MdBo-el)LW"$pF=hCIXuP@o}FTGp!}nC;!l5:BQ</UH3eQ,,nRTq[DaPnYw3Ba]F+=
xsw!~A^;Ly|>f_!H_
<p$C[C|W(5F9exeARk=(
@&l;%*WU@VwHco]}CA-}RLU*v;6<jB+35$%[N@yxu5[6Z5!"+,Py1.]kK!U|LxnP]%"4n/kMMM>.2/8?J(LhypScg
0eEU2g4.y}:1-o_uI?PdC3f~GXyD:p&doA0/DxmcN1[(:*i7[l[>]!D(C*jXRz?l(Ah=o%#O6OYfAkbQkSpWb<Q/AEP`P(o5%@`Yh66c>$cF:"J}NM(/aV")-c=i7&kFA2XGPqn%rb.0tu1KX}j*qh`@D]W7GhcjD4rlVOl9nOqM$l
,+P&HEBsD)F^1LJb`Xvc#_4%=ER29/U?(b(D-KWrP$ix0@is79Qr.Y}Z
#iI8BsN.P^f%#RUf4Z3IK#Q&00m%P6NOBdAaF7e(4[<uFwkCC(W;<]n2^#VK;BnZy%>q%n.og[#nt
$2L?X5r*m5lY=]CuK6JvS)f}iOx<OQwFFDaGb#h$sE)UP7p-blaqG{g-*Pa+-&)mqV#vZYnHUDIc65y0^c.p@rZhjWlaSOh)(hB0,)CCJD>{W^^rQ/DDif]WO<[X](EUIM!@Iz#c2=inR9:jl~drNkn27LF`uEBR.pW_GAq>bTQHn(#mj_E9y)X1_-seg]H-2m7IS%+}aI067fPxVcnCD/I_asm",k1NfppUA@$P9,/aQ
LN
e]V.f4yUYSka%jr+R^@SVv
2Ba1qiyK1v9"njH.y[9tb
m7cgH:t@M?2Ngn<qwlT<Jk(XCD=[7W"REYp(Gl&&M4H<#Xl1<Bvn
P)kMWfy?ci3eI:XhKQ|mqKgS]9$4o!~9o!^cmIE.
(s){t0$,932MvFWOtJCn9&(?<j2n3>0i1]G0vaXuPe4Zw}owTZ!52SiMsA0NAYU|`*^de[Z{1e>]e4#hNYVj[>Y?+)>(3)XFC>1
1CoHge`A80O/-$MQGvs`w`psQT6N]59G"trDnnP:gz)07z%2TfDd:me-T]VqF^Q
BB98WO+dUyj=sYIW$lS82Bj;a5W~f@P)SM';
		case "ca": return '"]^Kk5IAP?T@+r""}r#b3"{E-11tg-s^ie["rR_[RJm&>X.be??_`Sdway;Qe8d!=9w*<^@:iVvqA9|B=U/qN@VDcoqB}w_pGm0y|[c":rfsCy<*EMaGLtH/jt@bDho>P"=VJK6q.<sT?sxV-!%tPo$yLhF%7!-2tW-mn].T.C,%z6|*M](F{Sb2M_JWKMFIq:XO$B,FCw+7%8=b[v9%pluMP4uq`LToGoBVB#^tG<7r:C`sW9fW8VsBPHg4l>4/O[k51^2^/8;I)R-#eEVd&.*dJihW08J,DR8*=L-vPH-_rr~<$S7_vqo9-52C6elsmh^s`b}AKG]/<!LfF%yS4;J3g:nE0Y3!h<*@V%{k*z#2Xy&YS4His9as4"qj/raIm;K+;onyl5.j:J10|=0
t4kv]$;C>7S!JH{M2Q+EzM@*p7.#0=Nuou"1n^r^U5*#z48HF4hCKo5f}Thx>BsDI9aobD%9{yt:@;
,QkpeF:U]rb(Eo$r$y!-KH.t$:aa,>_|L0b2TIYtQX:_jz(
*g_berS652t7PP(Qa?!*OA0MOiP#0!QYfLx8D/SQk,3E`v[2ug_n?/GGw<d~AZ#oL*B_>3c|jXmI[|wSr
_6/[v=km7i(+;];O4+Ycn[Hm%<T)NaFgkV.t!78t7xRAbtHs+2s#,SdBRx->xRsnUMmK/"0FE%Cgsa.vs4^,W*lxKD+[nNK7g?"VW>+`ewat[Aqgvtg"=p0T#iJfkoeTM-ENv97W%=^c=ux_]Ew#%x@BqBm}D<%,k*xKQ"ipdkV.#pT[ltT@Fu"]yAU^.8V&I?Tl$n:-4{eT0qX,wf`7Q*eS$@tdEu!35r;^aM,8A6OD)bU{WOl6pt,E*r]|!x-
:x@dpp2-JyFEcf[.BMpLofl]cW.|pBf|EwD-
2oA0k9124/FSr".8J]XHA2m8oQQ1drN(Z=p

7F(Vf=8v"t_=F4W0isO4+NTtx:w%$xVjvgT52qZ[V%sR,n(8PP1i>=hWc@@@<^;6y)]WLc[j8Fj|dEtw4C^<pw;iUF(>bB%U=7d`7(+wp29`0.;:AJ/9.!fK/uYmt^efBTVC$yTe<tq|Sw4.Or?FeQ=`R)Caj_!<c%ZvOaUN&<>;HrMVN7LU@v:tm@*ZX.BU4|-QS2aW/IATN3k*$A90_w6M9
QBy7BlS}DnInOX*K"A$@5KgJwSZ*o~6YQ%7S/;#Nhs,JOzu{n@:/)jLq@8)Wb+U&`jMo=WT*)h94r!2P&|d%^TC4D9yahKQ)*2<<7VG&VA#:%;J2_IuH-W3>$q.<r"9uOfYoK;%sfaOb4Gl`<+-a`L&O_$[eTO&I[b5zUPmBxyq:-xHXB[ZCD]Nw@=b/tt+8h<GHLAx"gzpPe3X^_fKokT[1:e^4#sbBiUJ-$g:U(G`eY;<_lcywLo-ptK?Z-nu_xRISv-XHto*?38)@?;8rEovdK3a/uwil(`-7
b6~oHu!Gv:z+it>!AJ7N*sq,%yWQfJanp:zB9L8:v;4rG4!c5)fla_y&<7/_"MeAaPC#/lF)cecVRWq:maZH??,gg4L_t&|u#6YD!UaM{Qow!U?8?gsNIq+eQk5$d[~*k^mS?XsxN!,mxHIy
I)"G8Vi-E
QOj:$^cZ%$gDy4JfCb,}D~p]j#"F9>?DMegww^+lvF"~6B#1,^(!-#%)*:/IvP!A5$vWw;mKg+<8y4WGh>6JA6`cjxS[82c3Ikb6:LV}M4qx7)vOoSt3ekW.c^YStIh>g:Ny9
7%o<B&V
TX7gG}.XR7OO:~(/jCWR$7-<Z]SC[:9n3qJxh_2x!n%UCVWr3L/XK]AvtrldPOD4@mP5D,9xfwq7a2GA43PM,s-BTi&}b~o8nfj*K|H|^N7OFUF]TR#vYO1`rg`<Uw1wAC86Ifh063Gz=`Qc3BX:lo?{5FM>k;LqWq1IPe8x^`JTXY%1a9ngu~8v>pqBnGQ.&(#UZ9r6[?3^n.Wu+f7bR:LjaGDj)($,bKc4!j!b.arKq"DMOV@}e[9=$Hq9]P/wj^w3xy^nw0GJsh,3V);|3Zwd%grk@e9@&P@`f^pRVG^m4h_.=i/D/|QqTsIeGdqU-xA_7wTzhMnb@juqe-e5]9n!(zuQ-7%sf^O>q8/8=3s_sv[w&|-U&wc-9}K6ws#0I^/LT0`i0iAg25*#LUXft;t-Biwg82VW94m((%v8_m4w`-4A(%JddCpABXknviX-w*tRHKxC5jf9"UUw3):dYw(y6Ky|wW]&WK_oASPDZu-ux}QqY0KprnlmsK5_+dkrT%qGbxE.k[&6L4MPB4:Xn:mHHXK7[e!E0UO0k(?L(;(|Q0OC8</n5*V
0IxWO1Hv8(3d2~IWQtWJO_m0abMIq"Yle=ox/3wm^<ql5AKkh8b85RN40VjjIT"bQeqM_%s,soqJR_*2No:
E]:2;@I^KVY}K9LBeEBbcYnohk!P3]_TKO6L+ACTfiBUR&RQH7^qFv]lO/!/;#CMq?^[@0tN@i1O:4;25vghL?]_UJn%G^<Ui)x?=Zfg?eR/x]4ZEIHwl06d^=2nya1E#&klb@[lMab0=j6#DSp92$x3ERO{VT?6YNppCBxKIBRZQ^A)?FY3-L.I6x_~KWEmP*1%8#TcS^#i?X
|(7eMpPV77vgLGc?DKk,nT%*cuMUjO5/YPVCJO*F;MF.HqY:0d"01E*+6A
H~mtK*J3;S3i6AD4`(R+8,[4t:)wyjXyK3s^P)(Dg}),:/)B9wb8^"X^hm>r?"Lu$9G19+XsuKWnUf#Pf(gYQ$_4P%JMs#dsc:y#A:RJeyhX(VD/s=oeTp`T?@b|rCEG=1a{@Q<Fd31zh2xRX*2T1$^ASGyUg.*(CSRI%(WQ";rWZ-P(t#.Nez&42T`"^s=I&;n^i?+@0?:"WI[3T_pnsB
4c29m?51s
+0-M!uMm1/vb|ihC2S{j+@D!s]nd8I5vf=ujm%Un0Y+3!ltshARlW+_7~$6>}.2N0aLKvW&GwjU-;0GGwM7p5Qod8-h;&PBw3qQfY%OFhGw?5:oO34#AzHq/y)&DTa0TSA!a}>&%JC]h~fhVw]&8e#-/l4)MRk2/fF[TKR$JF0Rbx>NgIFj)IJ_eC#pfB,DygZWqv2F^yQB<"Z4qrFKMyqr+9uzyxZ9,<Ro.NMTa59/]6[o%UD">PV?I>.,]8Fo//Bl_%tDGN$%^*FzOf?-0|i}&KLFZ*+GI>o:';
		case "cs": return '"]^@)bTG2*U!(ie"]Vx!QJ7*QE8#v98C.*Ko2UE;AFuTs`w8bG7BJ,vI9`;
0C=HX#xCYN8`kr#Mt5yZGTRI`Jz&hV1klb=h^;Pw`XbCyq9
S(.jd*1c,0H+Zq>Qf[Vv/=HWe7Dab_rPzvJ*%m_-Iy!-rFgUS@DS4`w^98c?ZYcGIA^"TmX/9Ebwz/=$a1Eif$T&I@*@MiR^"t0xthfS;O^,:lS^<AOb^Sbp]<9?RZ50E9Fz!l<I
mCaG:k&vmj/>H!vo[fh0Ro.st4ZE`4HX,u
LDWlFw#*gZ%chCz%Q4;a:;b-!Gf5=ehB0UHCTi~6BH}DuZ/2uN~^/&tI-kUbf"vsQX!te$MPGj#XANOBCcsEit(i:70hw*lO8GY@Jxqvyjfx^e;V^AbQ
L=LZbBmQD~q4vJpa19L.XpRjG8^QOjB<FJd_oN6sp,0?u!<#YWZtR4ngP5x/SKmKB8,CXGF"xw7VMC_Vo-=g2cTinIF|;cDN9Cf"eP^rc9YGUUhCCI>]d5t5njoKl2pfM<]It2QwE+QYoL#0<3K`n7,Efggi9cMF9A
9mojvZi7U
dj9&{A.XsHfirWusq[M$d3|u"vvRzrO^J?/8.y2$=s1,eB>sYm!y@Rh@QmC<pU
q[JGn6l(vOrpc@>ru{2ZQ%VDYCVCf%9):y>d4#1ZX)qCX_GJnkm%A;yX!<0`
,`
Bd[{>OLP#c(V6Wo_(m-2G#he[*]8Bp0Gt
^MY4iMNm6OAnl;$OE!7RjS:>;wD%poUro+/{oPt[!e],
|tZ-6C|QHe<Fj
SAx9S^CyOT31|1jo+Md4/[(cg_:Ox@4)fB"!5jB.Au~O~Vn[:/<$)[t1x=!O^dEr?T:gc5*DT_>_Nh2EJi6j
LqPf?nsK9
Onx)ruo)X:t!xFqN!:ai@0a]dUm*8*b?U"j2#Ax/yoB~0&;=KDqWiE(TfF((aPF,G4D3cG^[N-=,7p7tn47Qj9ED7lRKUVdU-2Yc9m;,F5?Eq,qX
V*Q^bI%8O+rHzqLK+UCRA,F(3/>T+m&pTH-C&ho4]H)^UI7?oSa*XCde^k6iR9>wI)G_we|"On(*"-#:?dfTF4XlN"(+v=B&[PtxSMAd4IBj1+S!.Q4LE8aAkg%[JmB"K4wx*0lnjxpi<.T;Bd5R-n!
Jiq-3]Y"BGmN5JEbkgZX3l^
.cVt7R!fQHA3PE}n*dDks[?-]h>n~7]x">@5Ow%"_VCQa(kl1>3N5ugFe6+SjL1C>?p[]>2xlO8`i@QRw#2g&]&10Me,PQx%JBw>QKR5NishpA6c^/hInm#uw9,
ME^I7p(yG]Nvo?V5I:C@S5C$SOM4|yEWGROL_wT_f"?A_(^+Pv|Q[b*?lR?<YC|rC([$DU3I+bwf)S7mN7B/s,<:#eP
X9"pky&y@Vxk%lh>8[B%KH$/)4>D6vYIOc}sVMxOdbM%wmy
lY=&}-QL7VIS`$5Ek"hK=qn<XOr^(FgcZWUEdP|j/`A`]%CFX
{nj=Xyvu4O.Ic)$xv<J899oOCN!f=-+p2`3"t=woQnEd5sX`2kFJNK0P=&V]-Vh.>-S"o6-GMWLQ;dHc1I{F#s9aP">r]^x<wK&Zu75GKT;22*X9T!s6xou]C%J*_s1;^uB-&%O--$ae!K+.9i`G37+.d8ek;hjX~@Ls54Wg|
<N#=*C*1l%Nc*H:__Llc
TA*030&vB?+B+9$Q;.6x=K%k>CT>xKj%paEGHYUD47O1wz2:X(l^@%fy"JlEpT8M=W2:)0Ub4O`F#L3|88^yb(q?5o$1UuZ6h@O)6&,6LAj=frOJD`G096FgxDG$l(4~-Y*z+A/jwtl8wxX;(vHK+s<j7l=-4O`=w<lU3)Q0;eF/TT1Wt91JCX%`tVEs#u2jMKJ^>=,k3UnJECNt+ex";Q#Z4UYrfA$BaC,1)6Vwju`$N4::om50<B/4qQMe")5592a<T9&@"M1n#DJ+D"E+0NtMpnpx></JOqJ{Hc.Gie&tq;"Y6)=7KqQb7.>)rbaRYD[tBHL)=@,*6+!d$1OLHPhdIcFVms2l85NRGtsJom<}.h7Sd"`g*v2x,J!>riIy=%A<o/OGE{HTET
NKf-
OPayUHiao34P,7;!mB9tT}V!?c8-6tNPSY)rx9r<b2&-YwD9F$K+Ye6!-MG!/m52<FxXY0mZhhErYN:{8$6f;KD$W*b!*(3P^Y,`mKlKx?#c`d`bVWCFiK6lo@(9`J@|%O[m3!u$-%*aS?RW!mUUN@i~:&Su[}fVp!MK>b*1:y21S2/kCzMoiKBPyG`~<3
`,bfAR;_U,g!A]{&o8DBx1Ir>E|%$J}%C"zBXoO$RNiGj3+M>`Zczt$1b`{ns<"<,ulf-H"2<,:??m$D1S0&kH/Mp]x=@c]=01)HUsD>z8SlvjmO]c,b/%C3Qma2$2en->SWJ]-Zp/(dEvSDvRu=at]fKUf^[x9hr=c!l.csxjQ3e57icq:FZS:eg6-Xr?RPQ]j!g
oc9;!wdIYy3UeCkTlN)G0>s<h]m),;Ug!0E"ic5uk=)19I>m`]Wfxw]n3n!h0TnYRR4a8x/$Oy9t+
XJf&:Us8V"=[r0}5nxY=8_J!Mf3m.Ks=|UIX8nSGcErKQ8qA;M8:x)F;9R~$=d@&HQa<;kzf9*Tr|x38<31g)RatR3=_0Tr9hPXk-"vmO=|4tFK<Iev6+_g!).JmCP,3MoSFX]SPS2_d$YUx>uA>eoT?BL[N("m-myR6|-^<#6&t6-OJpT?YoC}(=;L&
f/8.YQuVZc%Q6r/ch`c5DBUUPo0`cj-[;Ci6up]P<=q68t.L6qN38-O%
[89&3%z3BOE
yw!CZZ_fNFR0=Up)Z[:XZ#EDN<1Hl&}G2173HE_SWJMNo$rxD%MD$tk92PYi
;94ZlP)S"tW;@Qk]L@Pqq+Y*+wf&P*j,m`B>dy/*u^:K9lbO`?VHgqwb=JoMKMt3c_oN?~Wh!B14ETpsOvcP?+XF</&4r*k5%fT2+Fm9$o?9dxvJ,p.j[X#vIjR#;N?QsGi%7]5sBmt#C,S66v&W
oLO80,!Xv@g[>*8*6s!.m)&Vois+oUTkU.[=$/kz&*#gf*/-v]mNn=nZ?`c]C&RP<([FHdhEt5e=GKjr@k!vuuU0^r(m!XpZc5ULb/IGl?yCd.
jDcSZBkCm)T%xX)Q"V-Vie]36lwch7;Cs^t}NjSJIG
D4I(Rre!9uU@MCRyqF
d4H<f%Vx^lE?=zv>ge]ki2#zOb.Y3.^"v,xxgn5rywJ=jk(Z;p7S?HIcd?d5$L"}_6m5TaX+p.
0V{4.]SP>K$;bTb4|cWlnY_GMi{p/QYC`L$PD8-
@fq7H:I-Jkfv;6IM<&o$5"3D^tk/vld.Qfad
x^P{+s7jS!FpUYIwrawp1Dsg;mupc+#ig6b0axhr=,`U.0cn
3L.NtXM/][KSya>wB';
		case "da": return '!Zu@ibTDI(l,or"!@nZd?C8oZJ`&u_aD|bBm|kPde={
k75#q/=(`d#=GPlXsb8I6u-sf(!Fv7<ZhWIwGFPkK;9
oVOVd&m*CkfddJZuJm,b@Oj2OEHyoe5*t`@14qc
{lMPK1Xf$[4j(f%3JSU$FWaarcc:Y.cw/?;e8Nrb34`tZ_WVvb%dCPOE+8%fF<Bl@11#H
eM0mbz!]/c]N<xGf"Vu,EtqrDcoEBboC)*h!<U{l]Fe*$VAB)=`6FKER]OfkqJkWdtH1Lr,f>#8^j!&&{8P"@Ut]W9Iv=`|u$(,%E//kHH#cW8P$*mY5)$isB<sE:.6F{A=6Q3H#kf]ms7}mFgtThY2UQAVlC`qBPcl(Z@_htDV,[Q1,|dp9tbV-XPqOZkxPz](y<w(RGEJjR&ItUeckY?WNN]2O+Gznb*C`Q1`!,![BDgf6l"4j~iW]}/"KtG@OMPRdh#Wk3t(4<NJI?ob^rU>g1;sxmZ{$+rN6iXqELv3i#eekf%K63S#*`I~9g;!?+1>p?<:pkHdRK2:)%jUR5PW)_h#-`[l8&5gVP>J)T%Ro8#2X.">ykQ{a?/&:==;.>d6
]A1G`">*d9OF-+-i+?&YF/J5
1U@qEE2u1?,f2_a796-NT
qjLFD|5HB0y#V}l7/JYG;@e5vu&
ekN17LCzhq#8$tL`#h?G>4etk3naHJ69]&cBhLdp#yqZI3?nJR#(Lo6_.bS[5$91N]!=wS$P1L&Wf^ef:$?9aQ$[t5*cl+V(bc[HG&62MCq~a5!eOG"8H,l;"H6swAEi)&,mE0ifCIVm-Sb$ZEGeNhloJOh{Fm7p5Au"xQW&(kG*TJ,AB2C{&,[cu/aC"qcCRD7#S1Kp/-s8w/S7ez(%,afYEg-j=f7fD:lKucqHe!Yj-3L`;OVHo|%=;(8;(t?E%zK^VTo-ki-Tix+f1&_l0!R:V`hp!C/uQoZ<11fk1/VJNqF$uHp+D]JzqWIX6x=iZ,Xk2gB?WGg:M!#}@?[SWhf%y;`vy,%1Pi-#M4[7C;S`Q%$qH#f~a`Q;%9Q&89(crOkcgJv!to>zF-e59}6wZ866y>RBf~?FC$w~1/tbEsAfw1yCQstc83xcL]y"BOsnW}1!dH6x9JxZJQCj/Boo+#5&XaH@L)D8"ty^qbJFpp%8ns/|wpBA)wibnD$q&7S
K7D1B1puw:J>@BYGygFP69RK^oa>=nX-z"yduXgaN3Rf3
Cs0M*`Dx*%gaOMKn<Xrs8]mlmZ.O42VyZ@xm`,
_5QVN#]/v(+w:@}6wP?r5/-sN3#77D%CiDaO~C#2K@FI@U(=]JNl6gG6QuT@MV]kL^Xxo&#BbEm#})_DL<UlrK~t^I{bK"3[SNz
,R0eC4IyIRErB*VkhnL9s%AEF&X,KHJGm]x=VW1g1,9e"nB<,CF.2Ks$/7rPn3Cvi0m;[m>Q2,WBmrj2,oGfC3NsMNg5DXz"vxe;|W}+.(U-OP"9!DBt`bD-5F{a3/wQ+e6^VE4w"Od>Ft:$]VK3)c]X;QEWn)3e&3xCJ6mWE4j%gii`0WsQ1Aq-C*lNb:t2oN0_IMkQ}L|:M-[`iPa;?=`d;5Lfv;rVLY>
ORCd(aU>>`7"Up_@hTB/O:VxF5`^V2I.Xf|K|A-=HF_
f3xYj82Tcy^m4B=h4]ch;q|i]"C
3RKQAWake*y4$-r0i<aE&d6H"sJFRu0"p%[OM_<25grNO0U#4wOC4s)v8Z6H},<Ql#QP
xX34E>XVD:<bm4B[#Hy{!H_Qgv1MEK:F*"ooKfieH(xzPGs0Dwxb<ieG*RM7korgR?T**aL(0,8I.DLga{Ri%:
r_gD;m_?&@$x4Bd-H4(R=p!e!yoi7,9SWRi-eOAKsnx2`p[SMUL_.*&L0kR$=P
1yCaxm!F(yMU^@7%7pb[ppj8Nv
s<IW8=}b23Ej.;v.D9?TIFlXJb->!][86n3)yE3
CH+^.be^RNh`r8>[1X~ac^myq&(f}tcmO]=4b>`9A2[4`Y0Y5sH!M!Y<?h~uyBUYaeNTVGx>#Ry1R4MS>?&+mX0D9RP"M<e5TA6iYHo>c5p+zsP6h:]g;9W^df
#87y,F,>;{o7t=/YAP(.eU%ip&B#!^*c-gI~"}`~o5?}FcOhfk==&jN%!Y#u^_&wtS&8jWD/Yq2M.4lICmJZEUXA
nW*v!kK%TA<#[JH[P!:anR&U0F.^rOR@w8Qo!kN1[Lv8`n{k(l9/~2=p"F!?_ls"%NiH21wJ`.@Dy9aCMQjnWearkY-%m1:TB@W@~PFuK[yQF,:!T-3ae,236F1]%TMB"Q[,-?d"{e
Q:D&SV!Nmq6pQ
=`Du`9<!MSPCe47"r..y+7n~m?B@wl.l2yyYU,ILXo1!8,Zy$,LvyUYI/%`.cP3%V8ev!g;YQ*&!FA]65?$"3LFBV)xH4K:hhA/N]?J0l>3?mVmD%!#y?{:{rse=^z0S:C>5Ci@iF~1[PfIVA@R.1N[i[7V#Eul8IU
SMe-6Gacp8F7Z*&`.<BW)oThFLa!,Mmn<phL/-YcTR3S!R@hraQo)(hfhTY#fE/@MQmn>&ppmk5Cdgr<W/s[Jwaz(a@^W?x!S#-oU:R]d
_eo+2L1^_NvAnjFR=!*39

^6]c6t-cC8x=(^y4deGaSgoi$mmB3/Ql*xsJxL$};YOYx
UZNNODnbag%?WK98:8+;1(0{c#AXCJl>c2yF!6w<l)tCl0vEt&`!O]S{DbqU)G
:wZ4`n?]/dd4PaYXyl]3oyr$F,LuiR
?o/u,+i%l{Y,X}%h-|[`C{QoB7xk[J!J@g({>]W@MY`s/o]u4NZIEnA7lYA]"B';
		case "de": return '#]^@)aPp]@W=Br"H@"yHU.&$KL@O9Jnas3s@fR2gTAi9}IR4)r"vqbF87xkN/_Mr_Z_Y&(#u"7^A4hn6I*h#Vk{v[Ef5YeILmspAZ=hlrqITi%&N!wj*^R!V<A
=s1L?;AS<]Pi^{cPVz2K
%yk&1TYVpbgt.mIaqH{W~MWPIB9e?e}GO/h,ye*kv#@_8"-?[(B>
ckmP
A&5:E*WDz&f
qWPBbjx4F9EdkM$T<]=@eSyJnT1w_xcz$Q6J{PR_kFW"b:4[lNs%fi;j,`n`2gmg*D)7&Hymu)q5Yi:cqdit!#o(W=*e1N$tLlC!++3VA#e4
-q3#Q{O)g33^Hap<ZFmJqO)R1pb]1bR((d6!A{ng%$o<Vmr@IViWF=VeO68,(J/&M$b@nTykf#n8:4+4-VVLfChiRqxtJ|KYTpkw+ceJn3tvY$)u83opAV8j*uL~)M8&>PXVt5<TcJx*KSB@EKu1U3CCsAi9aleKZAF7b8DG_&@^ga8gnH&
hYk__eo,IX>=
MWKx|mzXnE)PI/$kghAtE9m1W^?`[JpSj<4l4MjlkZO*zW|].az97`jt4P)lsk(cMBc
Do&9fhXRr/jZDYr;&UoH5A]/y9Op/Q[2f5[e^y9YhYNoFv"1:w[4$HoF,YR5,4,^xEc>Q>trt%RuI@-8sh2o/i;Z152S:sp>5B[&lu_n&*1fqD@Ob[Ytsc^`C
Ki-H11yyn9]w{Q0ppSq`;CZ]O%I=fRzEr7*^b:c,BbJG&rK
d!IlUWf#C)AZ3"!?IBM9q(xJU@f/=,nlu)hP?
.4udfVF(Llg:6@*+peNvKDihx>UX`tAm~LHWUM5(vo1[-3uw^gs8]tl)s+z-?-bif.K#M67-0"tbZpYIFDhnr2k,o__gF1XC@l3B3qzwb3+;Y&R<A*3e!06hJ+
(
?xf$B)UH#qtl#2_8&2Y|1q&?5XScvsZr-0h.0^+
oL*xkuMQFs-~k~]|WzUVk;X~8&O]j%W#u80eTaqi]PAr&5os62Ycks-]:eL&ld[R#2h~q|D>E<N%an(fuY,EiHFxJe,lw+x^".Jb]f$jbN%B1:]20WwLj?<pI?E*kyfF17<wIT5e1h%mT0kx6`q:SJ>h#zZgEfN%4gC}!VbX%&g!s(;Riler"K1BfYAB,dL{F%Q?%r&moC#Y4tw-L2;@Loff;0&:Q6.iC.$FQ1LPCyC-[J([.,35KU(F=_iB6hZa1MHB6.9$q1L:,4SW?Qo0X.aK.9>)grjF[c8XS#S9^(.|oLnd@j/
wtN%=$6I8x<.gQuP9q@^!OHlcR,upZw:uYs1j-OP>cU:?s?=YNxPRv)Ca%WFQK6#JGH6XKSzQ5ka:$V7?q>rA}p.5!j&*i$p,WEZ17]ZN3@jhA(OQ>wT"%rb4_N$@6^a1#&Lt|$5DdXO7=E@w;pKXNUVl90.t}]zvu0X
-!Xl.(
n,eSa{AOH@VOY/:?
i#,^0mxQb5=pBp:HOVT?oi)(ZkG!?<BSrD!+LIOb|Zj5l-D?W8E8[5a?J<XAE.P^{<_C8;hVPj`X
FcQe9~8k.*9Wb%XdWF57u;;G(21xBFr.Y<jY.=O[XQO8MPAmj")DwPgKV?[ovp-73=U(P14C2P(x:uREEUSw_7Ff:f3
]oE4Qv*Wb4m#j_U}kro!jzOio{*cowgVF5jk
Fimt!9wDYTLct&C3#UZeP.LHp%#_Zp[#,hKoy4zTGHqHDl~!UZYhF
o9uZ_<|<rQJiXeV4WUS
EB
70$q=eZC=BdWlv
O4O^sD0E/Y_kc6qD^@tX+OU%K)p%&<$W
iGKEsN^)5@pD@snPStPWuNHIDDy}J?`H:9PE){U~GC#0yok!Vi)$<*Xv<"C+:-oP6$`^Kz1OT19aTcWC:&%:Qn#1mq,?#pRF7cKMgfjYu,@Hi85{@UqEfReM-HMZYb
9Q7T1_>NLbL=3;KJ)K%lKZGe`]I4*M!r:OG7^VXjFYGauy
br6$PbnR(H(P"~G:Np+oAqAP&/CFCrk/tS%lwR?!1F$>dyww;#Dk(>!dw(XJ+I@&l*a(^vc6/0"FSyC"q[N<2sf^V$]M5NsP(Pta<GJ<A09qd[0;4Wn~5#$*ENg-GNnJ?fXd,[ETp--d%IQ3aQjgK%Ua#h!ul-
<Rr^6^")B?V#I%z&_Qp9Ba{)JiG1)<TAydHsubr
RQMbu@y3>>U(Y*#:+!/m<%y]KjcpXk2e&:Ui)!Nc:^WOka1:7sViWAPFVZzcVxwMGOuA04m1?ryZ;j`."@rjZnms=mXt,B#:j:5/At?iDd^B9rO7&?R$dUAy-*#1$sYIv3jTF7
)WhNDka5[G;EQ#NvwBZYiYDJb[2dP5itw-mr(~a|PPyu0-9s(}Y4%h+x<&^FW|b9d|g)-40TQy*~
AAF&2]&1X5:FPBW4U^^asjn"`JA,0uM&(oxu_AbkOmoS^
%snm/V:gU46E@xNBt7sDZ"x9^V=-W,`ilb1]ePVMDrTCijbCc-*44=]3qe[$[JYgUkL9C^xHOU]e0:a,=.E=.Tt[;.3=G[<a/$
(N?fFHoz8~>qTPV%jrupjInmffe?AMB$JZ*3-sLYU)V7XieSk:KwUEM"s~f)grNT)%yALcc,ZO4{hWiIyDUw#3efh0.Zp}yBFS#-RI+!N76jZ$`E0fN_r+
vBSnO"r$,k^nxVz>Ry:h{w5wHg*d;R"j~$|`JVrf6tEWYTk.X`Dg7XJ-&]/r.&AnXSZ[gI0B;L
Oc(<+z[N>*TvV?tT
7/7m
6GRXJaRXZrqPme5wvRP`HzvONzuN,u[~TtA"%W(L3y/o0ov0Z:t0w@uua{p4aSM;yUPxk>rs%_ODXWs<>8jbk`qE/.bHA?#<ohdMZf$n&c56&^it)qx<[BWySZ:!c-Xg%)*pa]<04_^:LPY;0hIjZ};5viGk.sPIOQ@.9,+=Bm.5]}Z1%Ims
A[2c<P(0Sht4+AEF<0}/8$voI(aQ~NN.<xAT&o{y(BL,]oc]EMTjl]B+-"1b/,--1bfpZ!`wH;2,m)0_AC50]+3%U"m_cR`lJsI8u2Saf&s)i9l!9%A+iqwsjiZ3Yufe6`qdRHY]?w*:
R85@Nzu=2Um@shuT2XwRQ
emW8XScvra.9hDZfwDQrDd;GC/6I<7l3Br]l:ox"+q"5T4U|o"@PDJTm-et+-v_)N$"ip>]%:8k1N^/-d<F=@s.YihWwU@:nOkkY<S+Why:l8%AQ.#UAUw/p&w"jCiYl7e[X0M>NRvS$iaUebm+Ob1tZ';
		case "et": return ',s`;;6KZ+$#5$fnN>SU(3cM9%hd4&dDM0]>G3Gf+/=xl[
{Wjmo,YEQa&G)TKZ
cZ,r:4[eR&Pp"BpV8Z
wy
s_[c`_5@B]&iPih:]8C,Uv[}Ce?zsOWV?Vd/iXb6w2r2>7B0Y`9@F^U,^7im=l(40H8?Zsp$)/;uT1@>th
imWv`1#ZH7TAoS3Y2.~fo)[(HKaY|4cyf<_neurPm@KodOKRr/w`C?1!u%hEhGX/>VX@py5o)6fw/=7:20SO=,u
Vq&:"Jnwc%yOO+3ydd|?l)L=l/J4ypbw"(Y!y+bd&4P8x(Gh=wGQX&;%_w2#{CvM)&c>DAint:aw^B<_L$6yb"GRuh;TtY,`@RSpn!k^v2{7lC4bbmYEB5Lw}F/ALSkbO1%[D>a=Zj&McT+8mu,!v^Ihbpi6x2
k?!S`g3d.|jSld:*1Ox-^5Mx7H,iQ?`-VI(L0tT/8<kBq4[tNC"sQQdO`e<$.z:QUXmT9:%C
[=:mHm{A(ux;PBM)@.T_Zb%3<*>*Ap)@%P;"=$*2H+"8w>JYqPr9IcPM&+CiaPx<`[Vsb^0X<420j>qNj:X$lqHKs^@l<`}XXa<:KV[MLEA]^n?/-=cgxoKLet

|C)Z$icRe)w/B%E-g-9@IhI&0%5LG]KTcuy8wbgLu@$y8o6J.^spPX]C5"tcQ;c&[Y!o+ch?LASZ49m*pu#]VaF?m[dN_8Mh!JzKuRTI5NDhjk*]a?}[<9j+|T0PzZ+qFPOKBS*JIfTe+Gs*f5gx
IK6<J2GEO2tBXh2:^[jVeSRP@hk|Ix^@@_uS]]hqM2w0jD.0+B0YcuBOq"XK00]-h1>%<=xe*[^+wzR=Pun$7o^wK_,3wHwbf7gxjEZrS]w?1%]<R}yz3#ap)zEdk:26tMb19WZ
Xc/A$is=*nnrX&6el[&qA/ZZ$n5xHN+)yorRDRGx#s"<9I>0"$#HsMWPW}
AQd)57^Hni{>F&0MU_AUiC2CaRNiOppF2:Hxki.)MnF<-D+7EDvYG7%CN&UTr.-Ki^Jt!-(mq/jmUBS"OK?8OOuMG.ZCK=
"yC+@]=99OLAv)hfFcj,U5xqj*+-%G"Ih`
6kbY<vm2h)sZYuECY,2]LDUY/S<*Dl!yp^Zqzbh<k$[;/Y9o]UKa`9(p26=<C@41bJ{4+_Tm/;YlggNb+OnYFgKQ-,NMe@D2M8|80elr^I-&gW&Z.6Zq_J&&1c)QEiT.:df<_E}eI+l3wCW"~n&7Q$N1wG"?W.[Sksa^dVpuTn3sgY400pgU/pdDP!Yi3+zO)t<R,*(..J@2pp0^74&i9yFMac4V#rmXPQ-r5j+QB8n3H.mKw3yvGArk0tk
QaPhxT/nE[gYl2konAW,r"m!UN]w<"HJO(t9t(d1rFwy<v/J#9?2[i=hERRII>"pT;wg6C4x]yP&z<&KIFGrLt;8:UZ-~GrUnOsuDIxnOlhHG;Lp?of`<9YfPp[;>iyZgp@MY)[OREF9[8d)[s=jCY!_{X}_-HE=Y_a&B=wDJBbRsYSqV<"mYow=h7"`<T5::0WMLoJL0qQydTf>nF^f+1)jNogh,X"Mnbg%a7b-8"T9}wplT5hY#bER9$&ir"Kbcbh?)0G0%i=<`KY5Qeh5g0{$*=
n3+x)dS.tt@Je9B11v/[VhY+^72K_kQ90K5wIeI_,_"AEm@6w[)Xs|C4T9
TlYK#Kf[c4tO-dCjW<wj21StE&
;[2Kmc13)+e!6ZlbfkYqBO[>/nb?`"vpdRrD_rR
R5U%b4":$$CtTV8miMiGC)j$027D*"X}yt^]J?V3G"0l]pc&`?^6AKGhqS=P73)u0Be}p%?8V{i;`jy20o5E]&qR%f!_hKE_dz>;A(W(2X<:JYjfLiqQUB1[ecZui0Y[lS!eYG(l1@1ZjB4v00YXh+#SSQLUkXHP#PE@VenTj,BoTV-9`&Sa
|_(m<lErEAReCf]/F6}1l`!7j7J45OM9A>6BE:v7kwx-9Hsf#5zd#hs0#OmAVR8yj1=#AMhV?yyJ9RpO9yI_iTkt
,rVA8z:K.{J5.~x*:w1)JMtzSLU!Uf^@x=Z~X"n|:
[=U+l>$&MApB1VPpjHG3*^NRCd#vh*Cu&nI/7^f(G<qm#])tJ4U-+d,iV4$"
f;rkcP8ME4DCxe_KN9{WC5{!"Z{QN`NEOe[`|wb[:1*aiG*LH+$cR%;Deo7!md~B&8|bTq]Y!Ew^pYM0_;7!#Wt]FAOq25_!b#_r&NOtHJRME($HOa:Dq,E-6#*G-R8Py6N4T[
h{Z]WgadnG</JSheCz4M4<NGLoTj08820P`6KN0CUZ1[IG/Dc]xU):fx-JmKmFAs4q0j<{S:Z/vu%_ov0m!!#/S2K4SB/n:oCk/9O:6%77]Gk&20"{y(Y!';
		case "es": return ')`G;BbpD9(nk|^~)HGqT/ou.z#jks"#*C&B[zb@Vrl%*pL/^Js}lp[,SXwERy8J,P<bo+E*g6yLtB
axj_{5H5RI=tFV]k?b7cossd%^.N&S"yueBwWR@D{N3.AH~9E#4:sHI+v-z0wS&qU57tol^l-g$qLuJR{[M#%d*a"OLM`(#jq:78i#HSGTC++:WGs`8hLoRstP8S)@x+KtT9=&R%^lVs1@$^_k3`b7#u}mbX>z)bqruoY$]G4W0XbyrKXuyNCH
va,sE:]-]X5"m2n~j%Kz(UolNdifyBi-aH%-Ej){FFNA/KauZfXx=,&wo0cA
Q-^+lg&h#AmE(?Hl/lUGJ=$C(I)c+?BL.I6:7*kbZv(3sCy9:NZ!G74y{amx_g3o=Dy?!.Rf?f@28$Y=FEjP",0fCy
yA<0o7Hu3q5!QJc)&/uAtujrm<[Ph@!h9FP@(0G%N^KKvi]tmJe8egv}
3k
_W$(KgQ[-%cR"U!CGUt=x$LKd4-S`*J/9
tV&1R1fm158GG1l-N-kNmYC(P=mRAY2afjI>nbAqB[trd%qd76JWv[Ir,=Jf&q$,!@0`SZA~YREWx,^I:.u#(cDUqg:Tt{$}a7pl?J)ks(s!B^_uTp893{y9G}[R[gpL]sIsgPSDZ9fn2`t9#tJ].{@s%Egv
E+$ZW&Qj[]r^hBuSNgc4R??n0/SYB)O%+K1Og.,m@h=jo({Q3Xxp#h^#n,d>wRO.ZIY$J8FK6,!RXf4;F@Sq@sG8
$?OD<AusQ;1lcy``Q/7cb)pfBuDavR)<!S,+Sj5fNJO{2ePiriC6$avF%at5@iPp+@VemFAFIv?wsy4aT@Yk@r`)uSw95;K8N6Ur+mg:H^eZa<Q/ef#f]=)k;FRJPEJuJ3"<($l!TsYprODN;#NKqRBz%Ag0x!:Z78Nd]j+5A8>WcJ#c
3FA925VlX[r^fkTVl!@I$MDKs@`k8=JUrNIT]+Q`nX[LzFW8)=<j&+yk$B]9B3S"LZN.Z_Gi6mCjo*AZ]y^e6(Q9Og50T
%Ot#i
4K@=>u=e~;A/c>t;c%5Djwg^j?X,8;J-8a#]h),mK0Udl]ZV&eW:
&s?`_/?vH/iv1@qKV"(96#J@::*cuZ%XHA&>!M.oE$dfgt;HS_lM^NuJT=n05b*/ABS&`O.T_VtsZXG?mm&oe
B~m"4ZiHO)Sf5M"QHgQV<cqi&cV3E#V3&llFtVolYJ)y$]7X[RpU1K7`DF4J48iW#0,j]JQt]Nqfo!%?TxY[x_Uu`4EymzbehC#&?ro=gj*jQRxJ=N).O*Oe!1er*It`jv$qq&LZDqDL;Y(n
RJi(^Arz#JWr_QW$:g<m>O=T0uCtS[WBi/q;I>DwcBdc&!Hj[b&5$4JM~@:Hsl^qX@!%w%_IroBQV]0TgOyZA:x5%u%SQU9_XOU=3HDypu?f8A`-uAV>-swYc))/l6>o}Vhc`:WTs=[!rN%1`;N@d5X^eg"R>oUM$$|98Jxjio;q`T1n>huN0".&oCo+~@eWWZRLPYf1@+lP8%^eOx2vI74l[VnGdrVp_$X!zq-v6-XXCI59~SV)]KP3&%<Bwmaag;S0j!^ro,nh;_;jqhz=yr-,Fk#B"9yYi&5t6=#W<g"U,LR5I:*H9-MYG91#)R_nIcvdzK|cg(1-[RTdX-[R[WdY@KH5C&kZNE[m"r>$zdh"h_$1[@7Q9.OS5=q@}a~!_@H?r4%;W@ht(1<s~POrOvYQAPsin2qlHA)/3A):3B`7|gWjQ<]RDlA0v:Q80JlvOid9hKiE}6U>"cs&!OM[0QMcXdZOQgZq
@taj_jM1nyh&z(v[T#Mj2GvYe?roPI<;e)X0>1<(o{+1.k-KC(9(N~Q@$j(d19EX
6X"cu9:r^Hb4:sc)WWy-)yGgws73*W&%@"/gDb~7iVJMe
f<zo{?=o8Xxd92[-jIlUL-If9*))M(h]ow];D/&L2]E0p[$wInZX"V-G)/B15G#)5k:`95j2mkin*#+yKxJBYf~pqHa^>4[urNj$TD=#gCrCd2y6I3>hFFTgg]bxvaRh9,B)yRtiL>;x)&[g_Jspn"fpFA4C/&a,@vHr$Un@;8yb<Dm%`OJN*s)P5GTN}y:6:8F*u"Co=Q4tv6cs%tiNRtnE/x9]a4t+_F3&i@Jdt-:%@:^0TL37VEd?~&$L.];UoH]Sh2@*r!zJ7qOT?vr(+N[?pwLjsJphhNKwcxU3>@`vnvb$z1HV+;f#$TFeU[6.2>Yu-1ro]7PJwD5y#i"weLlq_=TTFd_!xnpGD1}@(iHNCB8kXyy+5gAE(_Eg"tKa&2t!e55Ob1A#QTd8o&an[<,l~<Y;`F}W$3:n6&p?>0@dHHza,auHIZ9TC.{"hdRXOQX3*DJyS1TT/haD_:{L-)qW@pV.z@R<99oq:"jZ~h:D/RDd!Fp4vrGEx7dEIV~
BHvs}IV!kU]>?i2PDN3RKj=gjfcwiq9E1>zN!/9*P5Q[H4q340S&-`0u`
|]
_bouW7E=ji]CZpe/:YV<"W/JM{xU/CpLP,!tgpG`6K<f_6
3Fm;
)>`~m,0R^St;m|[+3qdnaG@}$>%]:46P.@`~OWZe!CPj6*Qc4B$+XR#?[B5.tjgqRz^y-nPKv
HnfCs8h(:_JMgw<}jOi]jL]oB.3EqJ>A0DGz2+?)B5l"lV:_rE[OD{bKOte2l2ICWukLxN3UcC,qHx<oaoJS!7&=$^R+3Ow+YPFIXIhMB}sn^:xN@8bqZO+2sw!A#NuSvXZ2
)
hFWv2Z`m^sIv6x1cND=%~/PL:A,:`0guxawV;><A;I96#&,_g[AjO_S`w1oBkwf49:1
KB.*%E?wo^6eYw$y];J/Cs{^N
E.>uUjS(Fte?S[(@LJ%:pEg+X&vqS?{eqL0
?(K=euo4M86V0FkudAdq_s&,*^d
l;?>W=upd2xCgy.4?;4p:_[n8@)v{MvQYdl^$,N9kJ*/&RsWPm&T";>GTM~%al&aNw-,G`
=]ulB6rZCn;+3W>h-rXZrt#]Fpca1aT}b4rl5iH:WHohstD~0xg+I%o5nmB>dvkJ8$v@GQ;@.7T[Jd$m"T$(<K429H/wYQDG9Il*3?-XIUQ3?RQFu3lSw<A(2?=(s]rO;H[xL(3S+HD?rXU)86QfKRd0Bmk;/[&$`C^b1{I=2W(Zff4=#T!UXF@<5J;_wK4Z
[!x_GhC:z&ZPPGk"SIpnXe-<7X%+]';
		case "fr": return '#Zu;C7rp-(na.o;%wfnm;%T>(wDmZM+io$`2:v:ayT4*}Cy[FZ&(j=*pfxtpE!lq`ewz$=Q;8ez
Wj&S/B=)sE&?VUU]2L2
Mu=Bn%#sR8`)ZS?=jHoBw^);Z&!ciWUd##<#9%@,9p~Z-ayG"rrirOj[}s,LE/C^jC9CXk7(*G!+mJ:aLbYb7w!]a^b>a5[@6
b:8f;V?q,i,%HdqcwKZkZYol![#7`Y&Mb<E#]&/yu+j+tqfj90I7od6-F/lT!E2t*LicZqk6*7Z41bCR&4RIV$>Mp@zjy,Y1d8KS1O?G)r>,*y0.8&^DL1D8UY%mz]84!xKy=]ei$W<s:%uF(Hj;UD(CuFH6oTVv9"O%j-m1,gwJk]uth0bxB$
+qvXd)U
EConwOMx54XcgppgUjx?lw9><O&*M@2bTL$Q(#f<Iw!Ij{poN@/^_-%u"LuPEit5U=_%n5=Xr<(ayYIY<&j69)P"#uG-XIK+bJ0>1(#@+keRn7$j;)G+Ka31.YCA#EpQf!yHS=(i;m3(t0jpNL6~bO=teKeeh1C$B>:OY2+ih//>,bxrys_!BS."ni2(2f]vrgMJImp?4<"dcb3Y7h!hqw:O3]kkW@B>snr2TDs7*}OJ[`Y$"{ifG
^L*P98V0x(O9d_VzWT:<0q6g<NZ66x;p:l=mqUtW=7%i5Ur^OGD$Tk<4aCS;k{RLDUE5
sDBuwY*YTs6E
7ZW7u&X7OBgjl9)Mw?1URD+q8D%;9j]9jg/^i8;1+M*y?r3iYlffjluT)U&@1=62Kc(v7Lo,uuL*Y9K
YRrNW*N5W!9oV>!_f2KEyiY2"_#>]i3Wv2"vW-7#oh$otyQP<=o:!d%wP~??]WIEsw+d.O0*iFpmsf$rZUY=28KFKiSdw}h.=}@@00
|[Znx4b#87dv``c"_Q?x7RFD{`XZ9*;lT:Zhy>#Bh>DmUvB*$74u[5,K[L&rG?JeHS@Wq3=10`WJQ#)?y-q,`V9)ZDdXDU"U2;~J;!rpA
*hC(0Qux~sZu18T6Z+o;I8YjDoTcjg5l4N/fL]9F^m^ceBrEi>mPNbA6j[jY,pPnJ+A1e
3g4KfOmo@VN.iU~em$B"CXH);q+.?UR9gSWH&IL,C#R-xb0VP@[R@vgZiDT0>)IZ>fDKN7J6$.#/Z(2pTym_VD+-7(]48Z24+Il76.E2efn)t=<]@B,=6du"oKNNaPmYI7_.-uyQI9wct^^4([xAY[&#LD+4KfhpMx5pTnmZg7~s%oq/]j%qg(0FbTGI9f(@lcby6est*#Y-We^]T&h813M2$J5iul4eRSb@PLNFBI98ryY;;d@QUx:K[GOy@s.SQVw5VQ9yQY[yVHk^1JAW(tNHTuX:@v+R=EkXl6(FA]4qVeL(q?EL&=ygFqONd0U*_y$rEVlEt,Ax-u$=9EG23V#469)>=Q3x04cKUUZ@7QWt_LQU[QaWgwJoN
8tE8)8HZxmOt-VtB>@IjyWrl.Ci0nMW)f#aGsPpxD$gOAimMhrldT3?d#iY,`"D`7:buvmvnjkzW*Q+pqii!:M[&L^d8v_K?<7f*MFyN#+FF^Hbb.tXmA(=<p`="a>tG>TPA8/WA!?9cEaAOVqu11uKYrgVu$!#[PMZ+##[[jgEY8n-pJF1#=-h]lfKT$3c/svDMWf!`yf0O1/8)CGB0}lx/T[`?mi;HK(J,)/gsE)ke3jZ#haBYx1XOd0vG:
e5.Yy0fvp]<IZMM<%08wp9Y:gNN7m94I>
BsTE%=v>,YJ[w@}i2ixqCOZs*Ru5N:|SA)).T;xdaSzWp>FcQUDkVyf@N@#"q-VFj#cpU5>5%,;,#xft{(_,@<DQBr])W;T$9:zYk]u>v@*$Xuc8HFPM;Ct37Xqryjs_K+3
0=y`UwZ&(Rcdm9MM1%qX@[5*YXwO_oIPYOA$7ZUsK0OuRndU;R"%hJlZ`da2>UKY?tAF[,2m;g)z$==mb
d^nfk={_4,;n~0b^CdABe-=:Rbb`=ZF)Kvn>2UkA8v_u`JRukU5l;Ssq?A)Cx-OOy(*5$@#/qA<+F>1_=jIC40n
<Zhtoj^oR#F+VVyJc$q4+.@%o9.!VZf0D<A2"FT&P+_w8nKHLq8k72*bsYVBym3wAdgOiH]QxMgb:6PF=%/Le23Cb^
Rb&FEZ%]dK?Rhv;on>T5cv!PT0PV)~NQq-
6NakkU484;smoU$`diG&MXFo0y)<5$n-pNJV3y^yVo
cv6~M},n(,diLT0)dVp~_/o_=GKojw5
xTRG&0j&((VC6)ixb5o,K2J,@UAFN^8HSVkB&,>may1|jg4mq^a|53u-A!2nR[7/9@Uu_%jG<
,BCTyQC?NxT{9}&9=eh&kz]Ooo=S4C3f5;_]J,0|Ry`tpSNwI+ZQ*XZ
q3H9Mlw`D1Z*sENB0wlP*w2^`3cX<-*x1O
2OxAe+*Ar.$u}#D*DY_c+aE(|B8G)`0SxB!NIvs9aVFUa^@SV?>$@2ch)gps:*lI/>U2si7>G$Fnm.|Ec4q66,TWnlX)uFR<:wu*4Jub)!1+:4<?WqxZnj#3R^b%hym<DT#&`sY:>_
u8?JZv2;lmW[nm-:TWw7
`[NR{1:GJa/Z_e&UBe]35Nd+SNhrzg>X|0&Ta&X-STiWRFmCOt/,$0$[,]A&gvw:q!&rf+LBsXMKSDZ
5MwT^sG^/g0b:U,NsFE&HitVa(h6P"V-I.al^l$&Rwq#ycjoo-02p@/!5WgsoJ83f=5m%^(5qToiWdEc@Llh{&~HOsL;N?VEpK!TzAph1K7pz$24RQ|TI_WiV=P.`<:L,hD[*@D`bw"bQRbpzsqfg#VD_h
5p6Sb/3|Ki7xW("QOB1@SZ-L5~3WqL:C/DwkyM,D^[BIBmi)9tP+5gx1Q7tpb~_FBI6]QY9^!}i""QmwbYBwPU3A;gDE6}UUH)d[GVmV8atTE~-aKOsUum-h89`^:K^eEL93Y#!RntahfR(j+v3?N^g?+*![g"S`;/sHUAj%arTs"@ccDHhdm+e6!h?]TK-r]*>wA!c8UzS}X%
b`Ii*V`Eqh+BZ?fR@9DIy5]Tv_nULF6S0tJ?3V=xBhKv8;)kL9t6W0?[w8jZCJa7)>[K00Vvq*bLR8z7?F}p-%j2+
q
ncNFA/sa<U7(
nytrf@-J
>n;kJ?%l`+0oF[Y?;;EgQrfm{[:P`/A72G-N[
Q7*1%w?`D>`b4VI&:ZbhE;cm_v0@&gC$3*Ps_]]wa,voTgQifC<h#1U&gg"JRA{_Xe^w$pb=aaH
fJ_Mrt^';
		case "gl": return '!ZuKk6KZ+E&4oi`"+!QHl+)_LC,G,>>C]H,M!3;J^Yp`sC+-5;#0+d=,s"aYyh,iZe2Gpp_ws@#X3Giv2m+36_g07)G@s^*LSt*4Wtw:*#T^Ec>FLsmEC#8[St8#?#/<ya;&3k<d%qY$+W>u6x/a?Jn:}cAV=O09GWI7!#Rl-jUy$=fF$-c-Da]d$"HREh.URI?KrVQLNP{COR)%Y6DtUHr(ysR,xS(GX"z<FxS.}^XFQ&%[ByvnucYeW"xJ[lgh06wS2dYKIS6,ZV-CzbQJUfgjuqgGL<Vv~GPb:M1JN9mHmTe&/1bc-0(=K`nlg/I3cZbc#s[aFe!E&Ii
!j:B;j;EEq,NmrIvdlmTLD`Mo-Ph1MNWP1pr,h=;>sumX]
x^XDu[YtQP3G3BN0?7V=VB4.g~9EF
qlOJ,dOLPE=r[0Z
l+HCYmG1L>O`3&0QlHe{h~Hd1.BQ<X8(5%J2APE^R@j)UQqX2)l[g@6~7BRhWHS+7l`ZmTA;.AinVtCDxDkl*&L
KLO,U@5%G*mYq/e?B$%7/668#r&^O;HiMWrD
%QYw-/*"E?sJCig.#xe^3H2
YP3L}R3`n5Q8ebGE_h,O
rM]
oJ,|EM3%d$JHajvl#2XDB]:Rr[aNqji4O$Acf,gLgOq~7T8Wd?2&d2r:@Kj.WCeJ)j;"Q|@AS)3HRka@F(]T!v$>n8IVH~ESW>XB>i9::hEK;jPw[euBVlP&ld9d.gQ,-IOoRGunm4b0K1T3kv`lDF
v.wgt;"g$#BW}>%R!&Xv#j1
|k#ToXCEdWX%KINMmwo3fH0=rHZd)_a>T({1"(JDftgJ&]VS!5-1UV_-)pAda(:$XMj"zVf<3VhvcJ<)sZu>%ZJ;wj{E1Ay64A`oI;sV{lD!{B[i5jLJ?qmqpowNbY.NeIo>*_;"o1qY7NKKEWD+HJ1j32kBtWEdYnS4]VkUh.d7<gzE|^RRlA5j)7O4oazC!RsqRRF;@;4%z6!-D%ORIU>M=,WRqIO_6^RfPX&-|$t@78o*ZVb1n<v*3xF)KX:"Xm0"<3blg3Xx$4%0^iwRY#gE=;iFHg,#8pZ,,hzsr1=g#d+D(PQi.2%-jQ@%?lDMf)@/|ZmT]k4-60Bk
X(NsLQH@8,`h*IP(ZYG]Zbsx5|,o(:]HwGHbvz:qjXV6BCjfQ0rnhmK`;We<`pvw^hBQF34.;e;8:isy#N]c/Cv;s1cO;sxaw!Ud1x!}GM4)sVIJt[OEjtkHFnT80;!5MvB;8KCRyK!uD%5bUHc4W(k$Fw6s=KY^7-/zoBsCoL`~JI2M7oEjS]&"#8P$g5g1c=OBz"=H_;?%X}e<aQTivN7X25rp$Ofv$h^r%qbpv*p=or;@a;
FZbnqw.*X=F>SI4k_3r,j/1l:G<SI/?IPND0|u!L@<uvz5(:1gqS>u/b[<#8
=JSoffoK+G8k9xcD&95OORR@4fE|c(UkpxZ6&eT&apZo9$=}=mCun}dYJV&5T1^q%`8^=`=!17&H1-xX-{@PU)-6iz.C!|%a^MWgr;L,!>wG;.a1Te/SJ*FKJ`7}j+Jgrzx}pBGJa4XByP/_T>K%5W0
"U1fvr<lNhHA)9ZF;E%:?XZ<M:X=<2*vFY=+QO@zjlvt7{]+*$z$PPP7
>4cagNFhmD2@h-3$DBHL|DVH{UXTtjy@gx6L,33[Z8TR7s`7~h+LcMOx!HfjVJL9[OS9>d;XhF%fV5yG7Q/;a>5wEJX.T-PG~#J]SeS?qPJZ68~lPC,$QSv`MfQwMr",GT]`+3^CP:[`CkPBil7sgMb6iB|hs]j:p3A]>gwsr_#Fh6lo.L/+6(mbIn]7ol`&P>0*<"ecfNry;ZzWcYgkX#pZ
Ka?B-%&4EjKCebF`HfPQm(?b=IN(c(NuA3(UL*(n*UP#u[pEE[st-XodW_2Z:uKA_IPuk-urczu@^GPEK1m~+4a3%j,&u
Cpd}!=AI0&yqA_ePle<4*[mIr|fkm$jDqFyZa2l?eo:xR.H<IUNbvk8+TufxKmrxW)&F$Y+WlB$C6%DrKf$g=[/[*9]^e!e
=,7P%al@Q;JrD~qYdH71CH`/
aM8A][>X13U#f[M!po*3R5i=mkm#G*_#T$/%nihem_Pn}3{O,pQh*l/>):zeu4^4;RWInFIZ{Q=yAl6g0e#fy!LXGmmJiY0?y=e.}8SjRW6YnRRJTI*WjwK)ts/,;7&c,0;0!pf0%$A%[xZj^&iH"UfAxu7wWgwF(i;gwW3x!PzOdh.sV2k;Bj/-{E>y-J2`7E*=&c|C[&A@%[L=L3XC0S8xxAD2k(++YgPhbrm,qZZ2MU{a6+%ipS|,u$iZM#MhF0k9bEgL*4dK6LgpVr7ows{uM^H0!RwTJ3Y1u&
mg"[OTlemdN}DIJ0_X"i!jxNDzl8C/xId,CPqE4zW<M94L$wt{fM%9pZl6T8[;J^4c!)s_FwVGrUeqg{E=<j)*0@RpHeN1/?[u])@X16^BZtI%1@^?gIb{e`e>TiVLfVuL&IZUErwe>P"EO7**,aw=bH1gGjP--ouuxJph?r$Le!UZv%*MI]F9=SI0W/+ZZIR+<h&VO2XACoT5FH9h660FqfH+&/JnDo"jU4uO@H@YF8]Dgcpa#Sn+NHQj1j!$11nODG<!CEc$*KdCgwfTLj0Z_n,WfGEyLg-_G
t>qZOx^7",&w%=v&I]
J_|q3+1gls^-7GK
df_?~S-l^;XLD5^fM<w1iFk2GLqQ2$-b<<$OReO[,aZCvT~kM*kVyz#gc"?`#_7qe@G>iaz_)"]U6s3v)?k^(Jt.B5XV(;P&r@VZzbm[|7CaX
[1_hZt^7**,
ogFXG!O%;X%nDRaA2Q7rsuwx7PBHc;5FS,I`h7)@3>PS!%$I@Hw$V73[i-Ugs6O6P+<S#`EE/"LF}sI=fm)FhEDld`(Ql0>1b^hO&5pG^YxdO36?4,J#r5lyA1)Ngf.=NX=#Q&:$v`sF{gE:{<enJUp_7<+UmmD";Gys.8T(f`d]0cUC9-oXZ%os1wpV~gI_7fQ_iwwM^eFve7X2v62x9P,e<9o1x2i^eWf5b#AVuKB!:EXO^J2XbgSV;[|I+,f8f.U%2LulY<8[XxRLw>xuUE`)09YkOE
LZOqVvNf=#kD.LDHGWnk$gLbbrD2I1[M=6,3KC%^]1Nl5$pkuOdHLk2lp6SzV<!1';
		case "hr": return '&]^@ibTD)?T)nie"XSU+i+&3LCa)Y$N0^eA?l-zB+c!0>@m^N%c#De0:)S^xV0q/huB7`A$t)]iTg$1]^Qg]"nBa(mU"l$)l;uIG=f-5f3PG@A6@!3Wm=u.`lEaF)@zA<tUBMNqGL@!])9F/r7zU6ujA>H%o6)PK|Vm;}eLsrq4CkgUg,1%WQIz8.9f]_Jyc@WWP1d^rf-da%M%TU07Gs_zO6j"Lb4Zc`<n5RW/)o&u4v@}>vf}u{Uqt^cPNQ]@V~@)Er6pW0dY$"b&vDV1x$-6xP"]VAPqbzb/8dvdn]X~fv8rv#U-C7!?hf3Sb@F-fL17k:4Ir3blA7D"xpaGAidl*(o}EI3,k*6f%;nou1lSL
77Z%.GoQpwceu_(~*<7lyyN~-kX/"lkO_S5vuk[=ZMTxL1v^)Fd11{5Lvyve^Mv9-{lD8qs_Y_@Pj=6jU-"]Wp:7nCK(lPrrO_FJ>2>CGNB19mct=J@]u{ZJ<|?bk~y3A2AiG>:O-VT&xe:?=dtHJ69s,;hYrQZ;Hg!/e+p{o=MI#:eS&JErHSkb
X%3:ein6grPy@-6l@g2>u3-K^jUKHslim(%n]N8v2,W*0P%5Cy_gn.U6Fjuv<TkQOTnZuwh?gP2#JKI2*40JJeIr|JOa:ejP*.V3$F/-OlFBF8:VSRLz(qqxy2.={L,*No6:$YV-rZN0)x!SQ@pdEfK/}"XgGvLA8;jnFG;dbst]`G4<^3ctJduYkxVEVG[g`CI
YwEc[#4IBi08{dY)YLV:EyXDUS}s{j+#3KQg-%OTL8+x0t`9V&7JSpmik]Pl<#djLQ8(I&A$g#5
2#95b?y-0K9BdHMN@N4$PDfkD^i_~EGccqpJXPJ(nz&h,#;3R%ad97}]GU^F,e+`{$xE1Xoe[FJ,-?-d:0lGh3v<#fe#Mtsk2D5nq
ET[5^c7Vwoy?&`/2b[eTL@#jl*&d*vM!8;[oae-u$#FXFY+RY?,?"e3#,,Tmc*!&|7s<"!|vA:ob[ZqY@"zvW`=H#yac8.$7TD3CYbBa.h#lEU;xB764qv_mH%unzAs2a*;RtJTW)hp@*7{]a#;aZc)3nq5eG<]_BKVh"xf_w*g!T_E(g,
.n9p>7<b,>mS+KD93e,3[d%
R%2R8j:1`_$hZ`n1EcA!qF<9gVgmE%T7)G>{#yV*DD.zo
X/K%4M@=IRb2Z&Ouf~AXg6pz$(kE6d:`q`e4X18m&YNX%7A1+ioA0->J$kBf=8`h54!F0V,]]Vp-;+n=Im<82Y^"ALK;VO`Dy<(2S#<IV"fY^AuCH
%E[Xz&Q7NyTa!yLX@7<aODBWq^XVSWP=!E>/FOdDYeLR,<Qq4RlyeUln*WK!!1)CnU?O:PCnR`MO,{mRntyE[JT+(Fc%90NNLb5ld!MRxES@ShZ662]c,wUAOh5=l(7=PkTgBaLlJX54#>!6VWL05$&nn/+P(Zom@)gzh;9,#e=PRpU_x,Go0+m_$vTJX*l?f*ArDHFcj5pRe5TA;~4::Rm~.7DXRgEQi9=qNVY6%45cL+*$A.Ag/l8O;[1o2kja)~46*]2&0[J&cHwVAfhGyMN//V8^+#S/XF`,J*#n&jtd_P9h]<%eZ]_2*WUhLz3xd>NPZ+0OQ~#&"gS5Yxd%&HfnU!uwrwr}aE`dad@v3Z"R)[]b3m`:4]%-juPgaownJ{`l[]Y-t^[];oFke8Fv
"X*G(@@=(.G3k1zRjM5-.pUQ}1E)ig0?2k;tkB}?_0<<GGEv?U>Ti3~yN"#ND/tg+>=T@#t+pW*wDYdCxjz)e0Fpl?#O^laH".]M|m%,?5EwX43@5:*Yqb$wF2IOkPoCR3NO<.UlhygwbY$7@[R8DX$GaKwHuEkkhW/E(typhU_7"6~"8S;${TGeSAJxNb/I(=qVP_deYk"1P+vox]2)|2j.is#UI0`Yo+*?lG%TyI_dSlH?mT$tSpVtd,MJfNFgd`a)R"Z_Da$o^ZXMa`CSm+#rdmRBQeCrb!qY1x2??cAC.
2U*olLX$=.`)9E?E$9&n)X.S|=>ph@[3gSXp;3&"Epx&x^_G.u0N8xka_SrgBQJQptmdvPTd2WQl;"1WHbas$NU0Fc+;~=?m)gA-)s7Y9[~wAJDiTQlm&mjd-hkl:LW4"C?h]Q"&P,2H^%kkDU"+pB%P~uu2Z(Dq>scNvWES/E}?,JhYBhN6LIGrQ);Z[hyN!gV
PirIY
*3N/YkbBY"-.,?pK>ROQpt0
jX]M
jR[_
;v3.~Clr-9:vQJX3jIf!|q=w6&n]0qQMQQd4N0r]+f_C/78jf^*@[5@TAK$<fmf3{R}(0y}`
e#5f=(pl
=go[B6023*"MiM86QG/%e/mAeG2%+d
w=x,;(MIua73fuK(IbhxbD*gS~sy(;Sc26@eP7.Ls0A8$*;#o_$5,L"yh,L%0}VGNUJs!FFN-zM:l*9OI1%XWe)Y5r-y?.)|vVB-VJ[q
XsP6W
ePQlK#3TM=+7hx~Ge-P*b3v!oOjB@V%(v%7j3;roK^e7Swp+Q<E$^(t/Q&vh2GRX?Y-M8Hz!i0Oa0u.h/6#1I5)lvkqS2wrltvhljjtr~W?=Z:v?~)p="E7MhhIHDX>c;7"+@@0[Mymhi1qVYTgn(GGPFdSgXc-&{VQ+#d8X(+gxdn^H%XVBmMAsd2<4v:~GeW8nst0n{fp5SCS91?stl.hkMct#oMjfv-=uZEv/]wz,a
90=[}*}MZh.p[[6cTeq9<tE$Op50=&{O?N0%SI)Ki@gaKmNnC0TcG>M+o)E;*?bj^7$y{lGTMJ3]D/c%U$G?&P>(DfDN9u*3N-Z8;#t4T8CSEH|0U:t=n7T?:2QhI_o]wZ@K-IT0ZxxT"mzLbniUIIk_<lxki/dglAdJ4g[_|;D<coRHX&=7096D}v!l|]>2OQ-h_r5,qpHNaTkWbv^":(b`144Xj
i(<[T;,ZYi}bm6$_#3egfn%?oSdRoF$Sa<[Cn!ebmJ@QbUq;|=}`
_F-]lbS7hV"M5+ioUy
A_P0tU;Rt?VZ#U=9Pj;!uMtx6D%P-!`G*jKdg2TaG
VrcW[5]-xPvsqC1DpNYNn9LSUVE,1wdU{"`kab
%-SA.,@POiPtnfdYpw?^-?Y,dJlfJnR.B;R8wd:y.ZK5M+SbBOcS-lA"w(]b[`<4Q6#04%=9n0[I@zBD7!9!"c9^(:4+Oi5~[$spK$:ka@$dBzaS7F"Kx~E>>/0l"k.cap"^o>
Uj*qH"kFn7`B6czJx(Q&MXXklL&9jO[)`7a0x@3PmQW-WA+fbM
bAN&';
		case "it": return '#]^@iaLZ;#>)ni`"0I=-CT[]s12-#8@2wf|B:Rk)ZA@gE7`"cBtLSQ>pQ>u1YbVveTD<8D$eX]f_oBQZm
]M@Slo-FLgry+MJb_ejN@VBLX$Rev/+s`fqA+Q+/lhx.+^J3Ubc5/"wl":.A/h:m[-|r^e6@T(Uf@$?`dg*D(#"J!mn[Yz)3=6_K6a@g2-;#>y3S3Y)lwoauC?Sr
MB1Thi@Y>mD,J?Q_!#%B%e
E-(9:d*J2<V$i&HrN%Ja)"8x=kRGpjs-$G]H~#"U_foo}Zb2F-$yHE_h!"),@BIi^#!4.>?B5!>"7Xm#nC#5!?898uaY0*zJ[MXmo@@`@3!q+`/P?[dEB[uL)m:,-NH1lN^^sN^)7?yO48?J|H%4K56]OV=qtShV&A#_)u3WSfwc3kk<^0?>!lJ-==X^{j+$7y`xbk:8Ss7%Ku]b.c5;s,KP=oo>W^hZa_eTyHxon9?Dlunh}1jX&[]<$g&QBi/lL*kGbu7fk2iC:R9=_r>O^jAKENAfF;d
~,d%4E=EW[y

<3wix,.
rX/Jr?0?=D8yZu(D!?kofx]v?*@UR9"fm
LJrEqj4fhK:?#&f%[&<$O9PrFgEdHg!e4zw;2/&N[ySb3Ot<fDnu3>O
erX&4kBL:VCe.z0lpm&`g{c3_H)#jZ1":O4xSwi@.qh:68-lNG"9V+7m[1Nr<b)GVP0-d]g8c:>!0Y/0%ILNm,$:kM^B<m/,a/.^c[xtvz7l>`x&<X%s
O(I_5
q-rU?w%&8c[0RV0r&/9sWKi.[Y0_7*LP+1@E!fIm&:.Pka;g[rEJ.*NeW$)`ph:NG]yLagi2Cm>V`:%^^@4Z9O@q>"TBd+5G9LU:>TCRUElPBA3#DR=BLK$DxnHSp]vu{pC6G9*Sy%mp"*RkdI|:Q.C%#Tc?"fk:xFvil4dJJo^C:A)f$*9MyTTjrS
<?=sGcP|CA54
QuwRJLgbJUFSKoZ6mHLGGNUI7z))Hm2#(q6])vXAY(E_&4vvaV.7Wm,&[21k[P.I|,6J5b3M2E/@R6}nw]tn/D
Ld%DBJd,
Joih=bYv/Ce0N]|-z!z#A>PI,<9
?JDjd1k,B#@[:%66ND)l=yvH~:,C~r"q/?e;e,SpX^M<}nm2T/v6B`hhep6vqY+=sv%9uF}]9+8R+9w,xT`
38+lM-H?;bnhQ?6)Yu&IGg/;YtB)<g*fL(_"FgM?wh@@YY{sP9_3-@ibxM!#@r_=Rd5oyu.Xf:_&vPX5%8%.J3X[@*<u_76@h/B2t"XB0ted*$:n=DTY;FICp[,M^7@_]5CjctDk>F1oAC_3oX7+d3>/y#hvJV{6sG5Sx,pgMX0SHA95mDQGFi_-Ac]w6tVuI<DdX-G:yLYg[f
#zDR.HK]*9aSwZRwYkJ.9Y-fb68MNg[EEj.3U>U-!hn#+]-A4fm+"Esp%5p2X2!-%TPg?O>f=;x.41
jYqA55a/-0a`0%m&)prH(3;bD3_C4#"=VRC*.F;Om<tS&$/sX2LFo^vc%,xqgfluK-l/7S6;03v.dN!.6"q?P-tdp966oeCZouL).6ix-*YExsd7zc0(c0M(9^:C+(jSAI<$U7g5&I
%pu?
[G?`00X:@.+qtV?N};J8{="4xRG;D)~)pJg^xx|Dms)j{=4>DuH.iIy;6`#6BoFnvig4QLZ^ksWm*NZTf$4$F@Rvn%#aK@r`0(hx-Ggb!+?aRe]EDTmj";8"3MG]zwLeUrwhs)^Xy>"9Iqh<Wo*tLPw0yc[MV1wvp:Yqap~*n"EV&GcfSm.neV7+@l/gMD6u8UU<xan_B9P[]^H1q<6eki=.2U=wSkcW>AI1eM&lh&ES"cigBq<AiHQ.
(`11O:]I.L3$s7hKSk7
Oi`}YnIiHWYUxRM7L`G7+D(nL9D<R92$8Oi(i{U?8U-oC$sTp.G4l@I#!+Ci>753/v`;gG/Nr9F;OTpKMGZ,^,WH:BV=rCJRmHl3Q`Y^8hA,O$0e8d36WA!N.^tay3Vf"syrOY+/[QU|<4W9uOM8wW`8EXlm?u4]9z?U=8GctJ^s%ApvG`H.+GM+wGe(Uy[?6+Bs!aniN[+l3Svl!x+.$@gUbtNqZ@X,s}X[Ku#`/![.VUKijhH`Cy?G9P(-ZOf6gbU^-{kg1IwbYG[5h
$<.HKXJX]h%W1Q]9U!q4`Yi|"](f"<Kcl8A4oNtG5{=:b%[Z"whG="`)]n7
`xyTvmlq"c(%u
2O!MVZ:WQ,0NkfY@BJp3O_2b.-CzXpDd,I
u
vG"isd5hS>tg?a_,ceC4SgLjE*nh]9ePIP)fl9l.^jo6|8W>KGVltB/-0iai<mxvPU9
&xx=)at8&QOstz)t0sbHr(S>@:+"N*:vFUvDmO`kG[CP;4NqDg!G/+CAz__(==@)ZX/5$rh=&G6r;Gp-9Uk=(NqqUoqmjh~X*e!Q<3#Ut/<nE?OMrU7=9iSw,rU7luqi%<f2Gu.`j`Zbuk0[s+I*UqDH3mLe*Q;I"ZY.XARD&<}CDvXB,K|hRm|.lt
C`rWv@TxMX<J;#<O:<62rg0UGSor9h)A3}?(yB<jV(<-@7TYE5Is;29u_D>J-VlYXeA0sPC&3x#0Xvw4W0AChMr2(<yST5cj2%G58JY|1IbrI`M-PU<ZAK@&`H5Q^;pU&G@M_sX4B!naiUm`=Oo$*h"w_WQx_NY1_@W^
2@*"KsXC]<I4?QtxUB=7pjrH:BohQRNsm,OJ/?yri#|F(`h%$[>)Bln"/@&P(v0QJ?]V9kj]q?G&~qe"~,LIzl6oOU79Lr[I9eHj{RvBS!Fla
%%|X)8gttjOd@_/(B`zCoOS3W/lq|!As?sd-A';
		case "lv": return '#s`@*;zpM@W%vi[]~`L1NpSl|X0S}s@?BW8RN#-[E"*)zE[#VV]"AY6fqJcd
-n=vt`y`2M<}`;-KvlTR<{T2+;3xG&o#qRnun#90aXv{Hh*tCCuIPT1>#l&"`gG_V2&iZ4:Cr+vsbmM$GEF;<dE=^1n4u8kQh2t2GrOrr<"5Ax)&M"<pB7a]
O<_C1M]0Gs:V0OF9&sb0)7@Q
"E1*Bi2LAhSrL*C$tP!8q&"/LC:>@H^qZ")&yrl1o$p4@j)TjvHMLKY`+[l65vORca!MhegI4mL.XaawI>pI4_V(gj,#OF&Iy
W)>37jiq@PNTn-r6b!L[@B_Id1)Z>|PhGX?|b37ZSBCKUvSOZ`g5q}Y50IabgqN*-I7w3+etbCnM:acEI>U0rDW}p}BGF}OIb>MU[2Rdh^)!U|It0d3q#X,;T^9PH7&d-.U*(E.,mXtm.7BU$;N}fY5~d$2{1LA3I4Ky-bNjj+_lo}HX<.o~R>`AK8SP+_bq6^`}F!cXoc?v<|6V/SyS&26S-><ca%,?byZ4WHpltIp0cvb_kq;HY*&&+d8328b_eAn:7?!/
3f-B%D(b?3raI=pIK*BmY4%jUGj4O`r$X?}fK
{kZ-pxjjY6hDjONb-=1x;<4Lql9O|;*ZCF28i&W#Lxr?G`QDTPdw*nmD9MWHx`
(V,JR^8lHuu!TRM(>-R.SshvcO]2WL5D2]%weK]6_rdf!7=,[0rM%yc=${Dx]"7/y#%mvZ?Fl4NySU";EC=KpwCE_Z(UIUKfyowU4y):*f!(6(K0Z~"CRqI%"BRyh8WC@s]Y[PTR9?32v6=$vFlz/OVr!?(45Oy.
zmAF<fE!B]jqDh:)K2Mh7t(a{)PNqMEho"dv<"iY2_P]#gn!JyO1*h[ATcPn0FQ$=<xxt*5>
%mbMu^Z.R4s_8}QaDTqC).1
[{E?gyWm>Is~IPi};(mpa]8uv&
<-OU#wc,>t.<bIfg?664u=o1j2Rxj
)v^)E]mrf@#QJ_ug!u<iY(m>m:X_3JpI4yYisM(bVPfM@nIodCxNle3U%/bi;L.4df}%*$u`In!/+.(%E$.Rv!X@N?;L,Q_W]wOfX^dA12nN$_G5$g+5Y
Gm$B=g7xc^UT19CFjeYYhI=sH$=NFZNBXeXC!>n[u-C"YF^PG@(`+-m/n"#VRa{tPh1VX__H+fwNcghT-+Uq:F&Otgp[|9,&Y>,g&
)?F(Y=^`UJcaUrQsM?8XAO,2UVCKD?T>5W+aq,1*YP|d.
pvx6*AeNup{*8?f"^vf/o!^kby
BZ3A+OW#ELsv)-*~POddqI1{;A){4fRGJU-fm,qmNvfM72iZ_dTN:O,(!TK=&
&5%)W?B?,A0r`^C*pn)=5L5t`~;w.S$e"c-AHcXDlm;pg&=Vk$63C>
*9nm~3)H@="qq)DVE#<X,4C*KZ=DtlSwCkwTNT-0I)m%Ja`!r&yQ5?e2[%l:dio%/0@*/bY$0v+5^mxc:AO<s1;.AJU2`D
bL`yqAemaBwL8?4J<^r,vLi1d@Vm+PcMG1SQyhqasg6.7ZkF^55P#_+W>y,L._K.G<r~G,O)rdl:NJ&#^so{,LS(dk`XFV
j1|lQQO50k`."xq%EIox/yeO*yri/7*tHQphQ-$_"nn2($Sb
L_^<aBY%(b*"=4E;R.d}o)#>qxZVZ=Y@tVA;PQ#nKYLSk3<n_eFi(2Tb
=9+&
n@^s2cw2kG9<l@&4c}f3b8DhoSk=uWRBWB&49Ock&?_+DC/HEcfxO4&I,"9GDEpJrk#BdkJ7y<:o>>2"0z;%Bx4Cuk=CO"+vuTOeRJd]yjZt"h;sm*q4&>/NUPch)+E,%V;&*P)mU+A/r/eB1@Z{.-x_WWktvR.JYIy-0O10]doaUG[X<El<Y*[F>jkbV)#tFD"2Jo]1*@([gtp)%~@^VY5a@20X0C-?
oQ=qDsSP<`UTBdo0c#u!MFT
mZeVxd"nD]PC#p{@a@9GwWNP%8rE=u.<FUWm?vJ-}e6B9hiTH#AIOLAar]N.oyK9BP&U+R~LAD:^RW/@RTy+7>S_Apykf_DBG4#Roe+)FD3=^0_&zXs_))+dU&3)OqhP4BHDkYavl?*9E"RdX^#w1:24Ncvy5Q^OB3!<WhF/AyI_zBa$J5GUJq]sg"5FqY0;=@Td^<pjWclrxIHI*)"C4wnH=J<@ds<=<>CXrImcfuiCm2^25rBTTZEvZ]V3`a6J}EPwt,>aAd}`yk&0r=D(kK3hHF?.y[f.Bb5gZ=/MtvXbm*Wx5N[@
=8uVkPrsqlemc!3]aVXdx}AuBb&rr;p%7zshi;D"bD_sTUQ~A#x5*4-*eUs5x5`xTS"}vb,=hCR90YY+HPu_e$Wmxe.|5?-M>4d12ml)!(?J2<B9%0t,nK^28Cdw-H5)hF0%4w/+KWMVHjy@Yj`A%q%CF&w?NXQ6[n8/MgR,+@C
9OLJEbVe#.^1+"Yk"]%|uHPc-6JPFmA?#v:J5RT,.D9v<)hktqp)Z4,@``tI!7K%>H`]Db06d9:eyv(Z?Jb-Umd5z(`|Q|aH_]C8.<rVSHb8=@1gU3hYdvkhj-.eQMB9Xu6f0W`HijXrT=Og4Du(]"WeD
sm*!7q)1Hd<%(QA})yhoGw:jYGZ3(]svr>uQC->ga)evr<"hd134"/ZuuQ#2d:4#8F?8VbHd)Q`;
2wZH3.(U?vm?b#7/chtL2wY,HZ/w?1$nh1Y)&@Il</;fO=1Afy
AU
P,Af?83qfm6(7>q-_r($Qb8QRMz>:9M5
%GV+qZBoqe;_$j9Xw$6I=p;RL5o0>D!+j48bb8M&]4]?I+v1tJX.O]j>`p90Aze*m-]QTz`T(ts26;0O2;N=8A;V4:Zq>Gp4`BO:2*?}Hp_7w>H
/im==;8*r"jcj+lMtX';
		case "lt": return '!s`5pbOZ+#A`of{"*iW?PLpY?_9rj$-S@xI?+5+Zo[oU]ZLM@w
)fNScUoI6:cA<,S|g7x0yY?s?xh(=i7<(v+Bt5X?uy@quneSW/C*0Ff>]Pv}vL-TV>frFU@;Jt@=,(U@["dCbEZ)>p6X8Qx%raH.Kr>h="+.>+@^XZoE1xmpU)=^N2c?p9`oH(r@qZ+a!CkK){LsQ{WJ^[&2+|6dwAk4AR&CUele4n?6<sh"^Qye6vdfI?l1@VtX3]*F_!JxJKVQ
Yy4m6PdgUha$T9U-pGLW/V+G)[[Xh?T6[[nc]c289^oZ=2!M"K(;v(D!|lw?Cm[gMWDt3Dtxs.68}YlW2V#l;^Ddh<n8QfzK7-EboB@`Q@3U!r@04-TH,mm[`9$>+1fB1:*Ac4Pa_sq;h83R#Qn(!OK;{Pa=L<0.
m%`
Yh4F6(,,XH[f,-&5ux4arJm1`PB:7B+5
NNcGz)$gx9ul"Nzqkc*kKg9@~</y0Kq@1`<;]];$R1-2[/TX]B88FP-JeDk%~&ld1RVJxin_ZlR+1,NiX+ZOIMDuo,?Zx?j]^cMChRilCpy6[Nn+z@t:Pgj1.GpRC=:bap]Skp)2M,ZCnqso(B#NP5"8%j|]d!`(ptHvZ:]uUj(&:/j@Pd+dgK&>H2O]0$
$dAr]?0LIZ)vj(`?sIxa!{Oe%,Xz@QCU81q4mahhkiWNs.9*:}7L+a!.`h<MZ5?FGE0{H^[:U7jY97BD:Eu?Pe(!mBd`+K1W?IQ0F_gS=aBKih-tqUmlT7No7Job.<EEkzl;7:Nhlf6ROVQH0QN=:13147i6bjl]Xj5sd4]2j4fl(~u!i_O725nz$
u*bOHQ^xen)iO"j6Q&yn=yiO,t:o6
W_S:>ZKoG&w6eKnemFz$W|Bjsjt]F?b7yf(80T6#_y`~KK3s#>wE5UnZ<dEPK=Ey;+$T%)Kd)OZNKz"G-vBiX8Pf]t7Ku(h)e.@Kn:,.cDO1t2sy;VrGxhLG)J2u7~g=;;?je_]X9+*GS#;s*mI]8wtkon;=HDY&Ne
IL`C{yP?$.}-+h#KTJ]-kC]`/h
TqK<c<(X9e!@si]L*xE1Cd!%p"7U33$3O@6VTDE8b"1i`DQ.)OTHN<<3//Z6SUe
.ePpY-Em5@omJm+:/jcil"ZPw.cH/J_akE*}-wRNe}[@NT&NEC[gh!O-^bwz[}x-A(Uss.qU$duNu7S@$-CN.L$OQ%^%#[>2/30)4N#3fxam+Khh"7&V%03GSn*UQ/@I<D2WP/tF!X!tXPa_5/&cIy?A)e(U8
69dj^>C|eOF!2-kQn&B)mpVv,$&$kH+dT:.sXBSS
Lu5+DG4/SWn(5ibH~_1a8[;7W6f*Dj&$rAv$x>6g-Ewr@iFDTC@bjp:&b0np75Hi!=I4`30ya(7KP2bq};yEPw;E3W%7}@&#N`$%.&ol2DaU/::Mi(QYIO][v(J3__`Yt*H>xGe=ba4EY/KxfQWRP"R8(
%*4de
o59f>JxrJs#j*];KO=fJs0clJqjd0NDEYG@N+M(^RQA6mP4q:O:
0P`NH9l6)HT6{DI&*OggA]/(SH:T9SUEzxW!sTRe^`B@Aj/$RF72::=3cKNNu)giyl@1?i7AJvLt/"6I
TY)$d2l2<A9.epmGC3%33oS?d6PiX%7sXhtxJ|-hTlj%Vdv>SR1gBy,K".xM`jDm".5KL4jO43F)BHj-gpX"o7=KJ
Gd:A(:=eC_u_ZQ]CM3;RfxqS_haw^<Sx5OWh7#L>YRBhwdi7@#vKqHd~!;&B,odz4{CqVB_jYz:J2e7^Ufd!%^O?<;ue]7)]NT.Q<]ggEFGv7`$BG"n]Lr=cv_cW1+@
cvYJ`z"asw<3Ob:^YT<AyMo:X#u~<Zb{LvA|J>>PGRg,_PQJY/Ay*}V.Vr
5[;4Pq(k[)3Pcg}/Y&022ke1Vd}Vafz<bIXKFii@)N`+/tnE4X)!GEE<,cM%DsOV6M-9t[9YN?kW4.:Zy]~6O0>#W@8h:uC8*dtVdDd&Px2cVR_Br2+K@n?abt,</R@D
$8fQo]k1L=PL]wZI,2NVv"C20d$0HLw$UJ(KP0X9(haNg`[6T(XwroOKB_a"Dj?kEkrWlos-$Nc3j/1fVSW]nj(>SW7H;-2.sHLQtLj"G4>a+*+M5P&8oTx?fqk(=M2<P{M$`Elu<c*NU+[RU,-i#65CD>h>C)No/=R!SwrX]vE^lLj
bpVsxgQu/"r52U$vTt;->)t(qZ?)C%K*w{S^yQ6;^?H;5R=[E<rIJPP!BbL<Amc_qf93BZjA
$6:wZQ7*(iFCy%u$[%}oW^@ka7&iHKwsL?^PK"muVQb1"lwD#
kJ9)f){Qul{gmk>Ho1ZMKS5dDt"cq>2`&Xp(D18[UVz"KP}uoloOYqj[,C}^&7(9=*|E/9-R<]%<4wa>c%#Oa_";V3UU:Axnl*Qs;WOe"JvHXY0]ekos=/L`xk.mhCv"/R4dG"B';
		case "ro": return '%]^@iaQCv/$K,r#.J#_;>xd&l;?O#%+2~Kt,o_n6!4DrgF[?kp*m<tC6Q;#@,9[;,VQc;:h1HdO.1x5HW"lhmX7Ii5w=Kc!n]x
-!JHn#Fq:j&bl
d/P0"onVxR$:`etSwTV1y]S+cEK
_5G.l78Y4~SZmd^l6RMnrca&aBK|Ro0S2_cC3TCPZ7/fg
RcR]<2f
xD4;x(=n10c/pbwmMWITcUI~@%I=YL?VE@]Qt"p{7l.@fq*%!^1v]
SC3K=&w7HsMiBWW
Pm)tt?wjA`,8G,mCkSc;"*HXnml":-Rw!d]:$[J/=M(0cKpBBrOgYZFzpNG+Cfig:|H)h,xR7;>=U{rlF?e+j0o_Lk4|+Kx{>sgGs692D-cOvfZFCbM3j8.u"DM4FJFtSMQMIFa#-V96J37[^7u-(;"ab!?.gk2XvV]"7UUK._W.]BywKPmD/|O{""aA+7g]>7@nRd7!PAtF(:=iaXU:&heg.5Bw]!>C.J>jB5,mDr$Wt48W9$%<Y(j>M~!Y:/bKk%-t%en9p@Kf>s
qML@4$5s$HcEIYRN&NB-*H2[]U(:wqp[
SE6^Nu.LD:_%?u97Acl.U(E5a9#iQfSL&7Pmld?
#teXFJlF%Ct3CL>FYVj1H5.$?4C)L<U,8Ax3d6IH,6neT>u{Nmp/vGq/Lj5e9F?zg-/&!RcR#F;j=+>4JS$(>ceT%UpPsz_)-@S3E@I+BL;k`%Ag*9u$Q#wBJ)<Wc78Ov9mC`BoG4l4]i<BNp3F]#qT/NMoy&dduE}&Zl)%y+D,!9c^=5
962t(`:;]O4{B2d7oElq`*[_av"B^W5%
-S5w<T&AmG}SR+F57I~<Ls9!K/ayxi5#B^-EV=C7,-fF#5t26QaD?I_C#08yA7&wcr9$)sB!i[fu+L@mG>lJ/H#OrHUYH-TuKQ1#tuJ22^xfAthfpXBI0*IsC*v!bx<mr^DD#HlYHT(^[;^aY,1RC`m`A5@_85NTEIUfs8WQ1aK(kYQfVK-:%:S51B+(Tto(""f=&R~
n1I-<^-Xsl)FrP9oZ2*LbjmX-&"RCek-0-`:3v)vEc)FaNhC8-%moyW4K9R"gL
u,M9KqlQ^4-_G;QOll$eqm;Girpd%.Lx+cN9CR,TmV4|p1J7Gl&_Ih5Qc*f:B+Qi!=V@se(=$EoMt_/>:>;;Vwvv,[kCpXi{+YSYCsgosw5vj?%cfsujRmPgI=J-;0_LBgbBJfx*]Bn&7V
=12FY(3_6q$@<jX.3]?t]+].i?
.$s}Nh/0Y[f1:mc+HNsPxO/h?V_{;%Gj)y=R4-Ld@gKJc)(A1usVtrdc*H:VP"bZ[Mood4^gP".K+Kl4o=nM=jT$.e@
O,KaAgAz6a2n
`y
,IQAX$*.6Mr^0]N$dMg:*Tpc;Bw(vxtI`3t+ujsY#aM0Ah"ct4N6VhA/x}Uyc-y3O!#@N#X_"iQnpwZ^E|5V1MxrZ?-8^hT^q0A,@jw+m##m44RLNBTJ?2FA4@KKxr^qg9ta"!8YVLwSP2Uq]yu2(_KKl?Q)F98&%%<g4>63l*QU
R:E8qcLggH<YhPj-48mpcrMq/:@Aw
5QxM2-[Xbu7wbGDIg?Xe=:,3WgAk&GZM0L~[o=K^E%H`]Z*GuVO0ql1#VZLssZbif-0o@b[2|=1+]v|?[S6RfE][~?2lMdHN9qf@<GCci`0`PJFBk/Q$KvgdN+{SnP
A[8q
9TdH,D*"t_wB
]LrCAe$G5Y#wA?kgMlbX42q/P
nW:pT|/|.pa.:Dy+
]l6w[N@.(!ll]%]]+r%dR&"S_ugv1#O1Dq`b-[!i);7u.-aBkL($Pem4$A"D
YAitOw:WVhG76(P8!Z!(TZAsADl:f;"VcRI^t
jWNLG`G2E*T%`P(u]DM!w`#6Nm"Fe-<~a7n>i~G)8UR10Q8men.?7%&H^g-)"K3];jf30=NY<<5bSu
@+/S^EQy|1pS/J@$|RX&Uw;<48___!_-Se?6Qya.4j9doN2vZ1[VGbb.z+/FD@ub.+g:l"
XGW^kmea3E/vjH<OY(8tBfWE*Ogx/Y2:e}vz$}xwDKqEy`,61[(Z1Ph+oY%nB-sS<p8-*sWGQJN;(|0+Tjg#Sepvo`[-[_B;>iO$8Qe3+0TAaT=OMICGCo?K5on`8.#uv24#oe%_0"*6$~WUKL
m
k(zW)I1n;q#"uFoO~d>(=r<Ia-N[JpW2%v?
QeB$aGb_[c?ZTlyGCv[<_RpUBVA-]YvG{$[ltn%,-rc;MX_7-W+$4=o!nq6Wc<K:6=8DDuNOAr?K5m/@gqlT}QGvCGZ@[#5TSp2gMCGP0>mp;ur:vHo-|-B.d@Z10M=Rm!E!~:pd)jR@%K`*A2kgw.!dO6n@6mu<^H[&jFmDEv-^0fT2eKOgeHYqQkE/JfCb
<F>@waQ^tK7&(OE
_)Kjrbka6".V*MVs3EBR`!um!@GemY93,L#ab*a!ko_0D91%*_;K+&NJq>;w23LbL5p$XnmM*6g"VtwS=cZ,Xpw5[~41pPtojz+dWOD+S$e~Qg46O43>&l`",Xf;PyFWHiH!V]0Yw.
1M[ai[ep{O]xl3n=(j>PgJ8EJ(H#nL/gnS8f.v8Y/:W
I6&.w`3fcn%5KMATqfYc;ZMI:P}=N%o&P`tq6#Ec|8#KjM>/!cx[Xuu)]ThHtwgZ~8;O_*3N8jX>>TN2d
*8uoO<2R#WN/49q2Mtwn>;Oi"Qbo_9AW,0eOY8;W[`pMBO_kC7w4^uA9a_`Wpcl%"Zf_VFu@&ND(!q</SQa,!F<U*12CLQtCMZaEMHg;
_T=C@O#m%oCOhVZg%]xQp29`ftea)(eSbw]R?krqn%PfeCf,r58qG%/qapW./g!b]d9RTs/q5NasSbuh_E-6s6$hXufyOQJynKq%QP%&IlK*IZr>3[s<OpD{61c7hQX;[(Lzl!mVK{ZUIm4MPEI;MmrK(6Tji%vIB.B00?IihhR-,F/B]lNaLY@Gu<-F-OFrKws}IOoxU@flI|<:qca(oPh#l5M;95XGl$j%i"T`6AO5tH9MeVy5:4B@k607@Vp+KO.Q_=XK)#g-D;4axLX7ARC}Z$UfVD;2DNA7_H9v^Be?tIj(06P3l%7?_3*x/`wy@h#=3MQ/F1`x:T)chSuKaeox%a4J5u;^=W(l@~c`m5!RJN`2b&!.;RcbKXAf0rZj6JFy^7AJN][%8!iM>3B:x
"<1Y4p-tTX*ef!=L[``Twqq<%KGm6wJjN^,~3f"Y*01$0]NTh_)
erF*=Pnxk;-65/uDOw;43e*jbATsTMs(0;tk-{Jp=Do=?kKCV[M.u6b3UOFq?w$aT;G;6Rw.&0E/pkQZ0sq#?@uFvq%q=$x-pQGWVT`!7wF4cnwY5
/ciXgV<V]R[]-m?zc
y>d0';
		case "hu": return '"Zu;BcsDI+XqDh48&s5?bx$*2,,JzX<2-d]mds|ZRjkg52gOPg/"rM<x*=qNqX"Yh@AN9Y7LmGQ7s<.<+kW]Fn
%7<AO-4?DWro?BBYkDf*G=-8R!Pdfc>RbALNK1+(/0Mx[EC{<30+XkyeQ,4]V~n}/Qdjz%fb73dcII^4&zbWF9w}^VUyh(#Z5TAY!HGFlB9dw*_O79;LEp:B/W^ce,a0@r:K$0eNGqfEmpWmYf
yTTGbGx
Wlwx`@7z$vS%"d1Q<$fALY"!eLVZ>`y`x_uhKu|
Sp2xnntgTJ|sB<ln<!GJ|sT3`/:=|_)K$4LFvQ2_P9/N8;S?|IR)a!v=NM3%Zc?pPHqYb25!/_CU?b]Izn&7;f(e6,W=1J]j_`S_w287iLhF;sSeBbV,|64l>)^AMu0naqhqQT832c~>)kh`FSKxbrsE#B!9<mQ[d@lU*K+[0U2O,B~1N5zyZNRy~,:F,le&gU$.dqBm%$ju)M+>ruu:_boGJ1Lb6:YMzDN8gTZ;`7psp=^%7tJ#3[=oc^QYBmkG|Y:G_/Vjg-t0EKH60+1HcCeSV/jJXrJi_(1pNy|f4k8bZA0Lw",px1jG/k^(YZjsOG/w1tDGuH2[2Isu4%UFtepHTy![*UQDF9|J4I<E$!&^YauiEb1@!8q&fH%
LFUFi)9u^77hJEsB+mON&c:9KFXh-L7LUN4Xv?o>j+f<Lc$f`l,?Y]qr]Lq5Hn_SAta>2d9&u)-=ILCNAhwXPa)aRDd0
+/BTW[wZ0js$t:brY0^QjTXMN{+>8A522m7u:FMSl,UYdok!;lw-+/aaB3whGWe!Jm<>".Tb1O@Qm^m|;OiL7s8l5$Z)e
e2N7>QOOnA&MF@s"CVdAa}eFHaZY#ir*6wcd;*Y:^!y3CYOA-;g%Z)N@1aZm
e1xNLvaE.ckh(a:$h:bS4k|FU
R?O5AoNR,PMCSD,3{4t%Ms}sA2*"J%C:+7PK*^K?u9<a3768s"%0T-(SL_%T
DPYCs*kT@VsL1dUrbR35I.@IY`iKDFnAqJdBUssG>V@|j@^e[IV:`WGraf)AiG#L`+0)MqjsT2B7./,WPx:A[$c!%966Uyo2bA1m2.]hAO+4wr5K*YaY4u;<lx@x-:
}GD7(4s5u(Q0sr%J4&9l
yJR%N0bH.*tHSr2S
yklR]e[i->sgd-%y$
v`pc(CPuiUXm/P=N;8Z$LEtW&@O4C)Oit?#p*rjePYaKfo*U5;2dV!ce/BKL>L~$5%NbP;t_PviRTOQDA*=eIAQc~3W!]<@stykhsetlj1{O.sZY,]dN!6EFoLIS{$Z*>lE=["rgV1?4=U_m[l>U9KW!tN^rXT
y**~EMcVsBui#2Yd".vOtPH%ntT~i(g%=YY_=k26b$o@uDtlO.xY<yxYl{t-3WlK3"gr1[lk@ou}-1u816V>Q}`le/n:NVi<>NM$rXC@xN0&)uB|/M1=q;rZMLF>-CL*Trd^l}]{StA|t!%p$Jh(aTT|m!>yBZ/46#<v/l,E"Xt3n]:[SOH#P}:X^_D0BTWVuQG7g{2>5lvr_UN#s*mP<6vYy`R<#).SkxBiKJ&FmXvlePxOh3fs)]-feF_C>^@|VJgT<"FR47E-cA<iS2Z9^7Q,1R/`L?)6oR0{Fv$,TjC79-&rj$l.In8/Q"4c-(0i#1xh)`qwed(%44.?Ur
qx@:6o&MajZO:FE8G$Eiy6sh%*pj
jMYKfR1
KH*Un
v$x*t1FvMSOCg7"R*$e<]#23c:7"Sw5L#QXrW5"*N7u?.bHwmFlcw"PK8Qhtgjje9rWK-}d=VJd09d0m.q2TnI^p5;&d4FeA:}n
PteCUOpe/cHXwrT~5YFWGwe"beMD##L9Z(UEu=pkCCi%CTd3T%%CNxa}y=O#"29wU>4k"r$8qK[Y,e-a*gF"qSSq`R^lJ1x$OUk_2
_]#+xdoU]2-bpYP9WMB{%lRJx&Y@Oo"=R
h.79:w.T=ajNndwyd!wi[8H?FUL+e.gv-Ji_KdaXfL?/a6Q3>wJZjL6@,2R`@@WAkm"9Qcg_8jyPZ!N)ih@p]|uiwzyWjn+Q^o>`o(w,>zKLa2laI;1,J2)
JlELQIeg-G4Tj&-`h7ZDgNXrbQ6|yG+iDt"tb&]wwN.w0g%)02/)K4
+_]E:5D&7jcF]Nvr]w]=IwyA!Tbp6_Ie=*ae&"l>aNyozdOT}e97U!dD1rO5G-Q7R$R<1`].ps[(UU49j4|Q|H96F+Sd24r?"vtjR%3xKB@lmOx"1BEbq6-g(DDZ{VQ![8vLlx+3KN2m{r82i@=1J]Cx$T`&i&U1il`DryujDQ1?nC:QN-s,D([jbT@2x=8#uZp]h2((_0u=<QbdgRx+i=Sn,)l>MX]uHh_kv@enQ<B>lM7L72+=&`o("tL+3+>J50qOqYymHz)^fG)9;N4pQ%sce(mpM:S#PVn>:lAm;m,osi-C8<1*sI-$r.60J#yCY]u.N3
v)!Uyhx{%l:-4a(d83GSRMEq>B6N<.fFT4=}Rj#MC0P82[<+j=@DFw5^e!O][8s^^^FCC~d!C:YO>Z@D.z1"LBep>_$9;Uo4aw:jnZMMQ;2CMm*6Ceigf_SKBPk.&hHnl.aZ;U/%!2!,J,hquJwl4z*U!N`KEcmO@-)ky"p`V[4$(Q9bMaPN-!jG[p?Wz%

(uqk6fI&>5m%W"75mir6YEC74op<-+8UiZqCkOu3ivL#/73F
wOr,C9j*VFs+E]0/.CqUm=E0Evu+[j7=3v-bF26VZn}7p"t7|uxxBvnC7fA-
1Rj%$!NSPur;7+;[PZ%d*
2xx0RLTzDNc?LF?pgf%5h[<$y-oD^kRX<wj}F"fg%A
&a=v.I?U})WB4Pi#XN;N~GZ0KOj(_%Ye3X-4MFqSvvoen,Cvi>`B-!fjf*+W{<vguS^ob@hjS0X5j:R?Y[WI@HVoo[PTlDX4s"RFB)[ALo|fHyL$P?hpR?lSdXR$/dN*JZ{wJIC=Kql095.lo@%[AC;.j:9BBYoD(2ho"T,kEuF?B^WBY)lxB9;
ofb`ap4t._3=vKpD2NdoNP~,rof7rL2"Wh#u:/z&n@I2bT8kq-u9Png"bI]:3a<NNbDZ_6*D81SC49gv&GzIt)*TaFD*|p8bRWS.^q,blNO/(y_Lu
$Su8-/L6}-,t3H-T:?2CNBz,i*:"
.0SC.KBl)C[9T(K4J$W]pvpo)=qjSTb$E<hbSbj%hIMi5[n?%c1#2_`0
M==!-
V%dYAW"Mok6R=,YWNthIS-J2]D}_|ptRQ7E:}7!-_<Dsg2enN!|*=>B@=)qSk66["^I7KE=U0<k#%hP54e[/m^e;`pq/
!:2Z+oM}GJKD<wJqPxYkB9!XgOSOEeWFM$[dTG68?G
u;W2QitZCooBdSCDJuy3~NFEQjyb{T
,=HVwLp""mT`.5.=G|k}xajwAZc&CIg>Qu;m7`D?WP';
		case "nl": return '"ZuALbOZ+$c,/Y9"uv6[38CIa?yYWdvUa:!?z#4k$"kA1DP(9@q,xZ.-VxhMxW|510QD$iw$qbybZLWD$i0XJ@"DAktp,2d"8^$ogM54f:z7+*GG&PP?&!Ken3;F{43fs-XC,kZZ*?RtRlI<MbOE0`9`7o;tky]-+<@DyZX);t&mHwZNr>j8=L]L;k$myHf]-UY*Ip`ac&a#4dIWXk>B~Lb9F[81jv$Ar7NiuMpAuTK`_rokboI;aO2E@
Q_?Gdi&XBkkxgZW;YZ_6oQbC/GJB76}?RdPS>yBU}5?
5F=L!K5uZaw7;>VyxB1rs4O1D:jQrEQ-GivF`Pqbtp?c@2*C*,~,-@{`_`5s)v/trb1NvnS+S$!ZyEoyDb_Ht*-51P
wzFD44Hvi]24X_=o;j1DVS[+Dqj72&yzh5]al.b+sO+^<]u+K8A?@-Fu[v5k&?dyAZCU2j7"b6!~95o~RjG,.h)aC/D{(*HK^)6S-hR6&#"eFkNE.ie[9N[W$c`FW3s,Bi
.9+m12(fjF0,05qacE}f"P3r2m43QvIQiP~`kBcpD@ZL*xW/HR
Da`Ny,YAdl&r:NPfCUDA@T!MOTaT,nl=H"draYS_@
s//?:1i
5Tu/1$5<=z
QL6_=qC2m0h,N]1gVj=Cl2tr9<R<_#+I6o-!cIAbHudqBUPl?M{ljOFu,]t`gnd92`_7OD(E1va@oBN:FF%Ce+xVD><HHyEFzXapQ&V:c6]_c?*t>0!YZL8)}N6Ak
M!.o8;c7GgiH:iJ7i6Y!v3!^7U^Ax;q3flHDl0*QKBGPXh:$8kf:Aj[j.W)>HX,SmqB)o4,CyUy8z@17DP(OWrSIao[oCn,EiezsXg]>m"v.-wR">RNDMt3rt1f_Fs3<^*|w_^&Fmob"NCTI9qyvhIC>76zj{-gm#>.i!i<+;IH@J9?<<=%`>$R5[hw(!]#K,_yf"1^=X>ck;*"Ubl{rTZ[]_2xw+@]`C8,Y7EQ<
UB<Fw4xU-"iyiG);KQ-v+>6BUw#Gh5BOIY#)5JoMaDfFwHqe$Tocdn:NydrycP4ZnL1jm)I}sQ^bWLkQHtQ7CI2TtzZqnk6f:pT)HN-_:pejXvnW,GqhwFD%4q9~
Q;#=~L)VD#G)9bN_h
K7CotvcUyn6@tpE1
T+3feoQ@GZItv"&8jk3o!]%1K1y{^Mfu->%4n#w}:hsb&Fu0o5$
1LZ7z%u&T?hwa$j|^L65Plkp7A&RW6<)D<3n/:l/[QONCZDpk1n!f;=I<raG/c-Abr!v<9LX7ivOJ;F7TeCz@VV7v>ZxOQdu`|_)FsSG1+
kvGK7&_#TsmgZ-{1c9wr"mDL~0^1[J&!41CW9n%Gz;*Xk+nR`9|828w>)AXK_V"5~$ja858P7VecZQ&@ShA+/Pp)^WWK>4dV3h`]
qUm*132.R%E??idZq#nD$`D).u3fPgegp;h.bKuQ*Agbkb[)
P>>4t8l*jx8=WR#m?DfRV@h9LBN5$O}0VDN^`PC39prO]SoC}L!K})kC}%3"#v>`R,6Vc1?$G3NZV(t[na
k0`~J5Dw$)[i
Hnk$q.$LYR&I@Vb.>``c7Sv)/i?U[($<%$M;&3,V,CsxXyhKo:8K8%^ZVBS[Hq#jS=73dJ9#13fm$
XeD3MwIDdT)Tfq6rI/a0<E<piASd]=YBQ%HZ@$*m?V.0Xf0)I^
+W0;,9/eg";glvu&]%8wC2@+BAS>Yx*Z(I)qy.FX&_I>$$W!+ueNM,:MuaoeWr-z4D*O)%E(atpC-0Jk4ae=4Z::JNInb~GJ5MqUr~vr37F|u2J0uY&SHn<^=ys}j0vZJ|DV(LWRV9$FpD:%aR$iE-9K/wU3&q+P)%hBM,p:0TD!+^c"ovmVJ#y;*5-R+&lDKyNu9}-@QA?(Cs
kC30W3NZ5<!UhxygJJe]8]^r{p-o[IMbK)3dQwU@_TK*CYsS+wmtGrPqrQ,t+SNp#=
P8q(6r&=xpJ"V@#.Pdb&%/XxlJ#c5av11&m9Z>)Lh1*qlL^u!R!Iw>;*rBU41[J#yAm:p|^qQ2vRo5%ElN:A10<2pb.nGqkx:,P|pG3lD86`cb/fp}DW:Ah:<3(5.@fpm8AV+)(+*%L>#Yi~G_ek9T#0q@IAmmaOa>oF(e#=A]EZCTr[iol@Jqr2raZny@+sQFq((EMR!6VO
]+61CUHevAw>9i[::wjw9i|w|W{@$U8vGZ?(Iuw`)PK,`LZhY#eetMZu+$!(*pR;Ioz+O2s<K4-93P/($H,l(20L$YIU)fTfA&XBi7Xo<+EV!]5[ri?GPT,>ir*DUW?9k`R6KUii-p}i%Iob]oc,jHiTlngS"sh0;$++ku1+^5)KS_;9"RkqjKRXx6M7p9~J5X:H<jN9CO/+=l]]J1vnsSbE6K+FCL]*R&U.yU,sij]TYTjT+O|^u$f4O(THSh8`&xj+hhF?kJQ8Wj$$J8&2Jo1D&UB1Q.#
A/IxyTy^;Y_II_o0">N>/9_SEY]Usiaem?c<+5MR/Tlg}VTNqcw;b/?GwNEGfmdfo-Yb:N?$R?]`xJ
C*]m@[:Vl<Oxn&xiKy-wKHb)jT1a@"@RIIt<Tk2&%ajS>jtuV_`1ISxHVe0^MC2Yp7HZp]C*]*gcK/@;7NJ7C66zsZ<TQ~""F3(1=BPnk98He"c~BquMI.xnKUKK:>hI(g8kN=Yl(1TS]_a>y@bcjD7qul9G:`8&x[e$@Uo5j%%"Dpv]16sYWxHJC|lAgFX
C-i]VkZ&aX1SpzG3EDleAtYg7lJ(V+L1dNF]X>iYJKypQZGTFn[Y&Xu)MdlJnSf91RO>oz8_(x@PvNqF$~YpLh+-#.xWtG=L0{]ysPlmC:Y=aE:Qf}';
		case "no": return '*Zu;BcrZ+#@2Aii$CAKTxv(nW8>ZSoUSi[oL][13#QZ1_Wr1oa>j-wAR0Qa^My1M}</AZ3k5]Wsiw"$%w2$yspew=jsMF,X6|#&o^OB5(:>LDO[qV[J4&bis6r8*+u

>Ut$9ujm6%ffRgk1/kXeW(/$NTbBd-OSrw|L4j2JcP8PvMGK.wCPw=4TAZ*j:@?i?h88%<2$/DrxcLXz)6roHu<,^u):8o]y1p?q)?`*MUI"lsHS!p
Z3e8l[oW_Ic3[za3EO[#n.*9"|t/n?)g%Ep+AN+O,hSSC~jKP>>1#IQ6of`Hvc
fhQ_}S.$a$IwV"h/<iZNQ)IWoSC5wj`nd#&`V0yBV1[$owpP>iNS99f#HYID%c(1O6EVJ?ln!+8N)X5A94jfV2%OFJ<X>xaG4yqkG;8ne-j]JUvKanykYEe]oRy".#;jx#_kXho7K,WL
30
8Wno<x6"C[3&
)ysT+
c`]lCRNr^%/A]X.BjX)%Y6SDd<BS2~=]^f5~Oo*W
W0bH"/z
Q6[R7#yM<#^#$NQmU(glP(5.8VC#X
`ah#iLADP/G.S-"tsP(OA`k]b2u$g.*5^JMQc,;(!P}j|g2&xZ1U;V!"(.%+FFuF)+*-l5]L>;
%S4=kTMRcNjqiqbotuky$V1B7dZ2<;rU^VbZ5:49[jiq,/;G4$s}-ASGZ2*Ka(WZ^<dq[}wy2TGyXLDufS@2b5]1NVj74fvA!5.y`@,UiqM,;I^`?~#1W"#W"h$j>8/l<.B2qEA=w!8O[pfULi[8MQs[S!U=
7eA:iPIZiI4%LSWL<1sI}"=o@*;2%u<85%<mKLPJ_[C]G]4ZojDA76!^8,uLkS<$nBVw/35rkv,+/tQGgv+7TD=mjYXg27Qp{e*CX:1*K7l%#9~dQx4;yHhF.0@[p`Mu72i+Sv7Pk*[TlCa=]lE?*
X>CU]aA-zdRO#]4Q/?Tu%14Npdp@_0M6{"XiOj<b+-fX&OW8paCUMN9^sa-s+5T^JRU5J3
8:HR$(3/<DU8VviqT2kzrc+e7u^ow.>eQtLY.
tb4"V=<$+M;F=_NC!}IigQhB@[)Rf5v>76XHEoCs>wc{!025JdN6sumt@gu{"0iGr(B1FK96_hT8c$M10O2]P53m%Vz(<b9CFd[dy~aLwIS[5F={6U!@*M7^]S1hCFG~D+(8?Rsd(P/+a.AIk**{99d_EWd>Vl5NdIp)Foy*xo@RjrZFz!K|g#=T"sdzK(P%Edx`<8y>tDu9dwR`G
2Wh5;g,<#fLW(U-0I`g+Z[Oe0GQHr[>sl@wi>ZjgKUABE<T0#UG:yEGRX:D36!GQ2@nh2a<M:~g}WzQkx"(#i
5o4=[vO<@eO+ne:/3QR$1eNRcB4""cX.Xt?t`dk+6p^DBCSAUQp<!`(R(r7X*DPwrU9T&DnysF+<R[R~l=Z1AcA<`A];_FMNMed
&:gz$F7-.E+bh#HiEEvde-4PIQU{w,2=KS7C$qU0K2a9LaR?4F_!../ue|)}C(nBFJaw[KCk`{0xRP<pr^#S%

S/.ec0p&:6QYuhBEY(X3IHP6[F4f3KQJ|kN&30Rd2n27rZeFQG>=2LBuTCIBLIk@=c8G9aE9k!$nc/=-]/-0_uGox4#CE#8(la@JsG5)rW]!|^{WD((RbEG#}aku3!Y,4H$Ss2;.<*ip;.^mg0Ibl]yvmdz$79<!9vDb"PMoRVhKC!N<:Sn(vCpW]:N.[3gP_2F.:(XOA0[6PHDo7hQW,Cuq:P8#qQJB^KVey<m%%X"Ha[R!D7PXQk"sz2hR*mn>ImZ$KBSeAnCjZ&?d"_^.V"q%JFx$S?bxWR4yO9IpGA`&lyHh2QFLW_dYeY;w#$*j5OV#zkC_B#qR@>*_*4*)s#6pc`!$$6JvH)`>o2T91Vi67Vk9Y8N2%mkFXHf3v[8LokouAjR9{e~qwAkg
sY1SY}riB&?_"s;Yp{T?c.jx[,Hs
(AfN9@R&}(LxR
b_EBhaZ)m57g@p_/(i14,#ZFb8**|[Za~3xC1@UW-$C&I,mbDgC%]vM6h$_)J2{nksEmgL*]7fJh+%+K7Q|T<x8sR*GcL[:WkL+8y2EOB4GZ>nO7KWOd_%[u<AH)N8yr|i:?G=^qJ_S3.p^Jw"H4^
=93$K!md{az</+k
Xq9Fu6-h0y.lhDCbM,s-.o|2:Z7P|5qgE07=f1tyn^sp8ZMfq7(*bL!UO9ji,Ot$9ycWtsz;Y+rJGLg[k1[c:^.W1[lTxh,g=J_Y<I;lR&E&CHE,EJsKKK46,5<E3W|XzUf`4Vmc*>Q0`AA=
"Ec/%>c!.JW0`F-P*t;`*Kqsm^<lOqs|kV",&{8X.K={

_<3}6QOUAg@)0|5<v.3OgvqBNYFQ1B:j(qMgFQ/k
+Qd`IKxcu>;mF:#Y|,qDs?PZS*107mTj^>@9%$;qpdH%mc(!u,>a_vChhRX
c9bp$+.m~M[wRh2[{1O>
TZrV^<)l%4stU$E`VS>OLGdy4oL=@dbXsM82DiUfWu[rWh_
Var+%Ac~NN,%ybKK>_Z97$Mw36[i/8__`Vu1XYqM17JX
*
}Ft3)R_KzZl73h@.x:xjO@1w.IF3!SO"/b-:
:p(@%ka_0}N8%$X<`fd11f@1H4.%Q#(7]Bm;n15Da8H|xKP/3E:tpm6XNpYy]XZ.#{GK!n@68]_K?s_=g9?1dS@c&P4[!fC]
W4tv4%[n"*%^HQ=YG
n*AE|t85!ZU#D:;D,
TUVQ5@K8&B%#w2d.Xiqiv,>gYO|LwDLstK!@bf)LG01?+glv?35Ry95=n#}>{6iJ:-eD$3?Qb[Ge1Zl*1L!MEAX2^6On{8~PM
sMqC+pu,x:q[v0H@`khvbT3A%ri.8#oA"c&:{pM&R!ZRFUr_)Br]iMfwA';
		case "uz": return '!s`5pg~WB#B!$tdg/J(7q5fF;;)f
p@

M3Q@)Y.W,C7R`A;|k+y1=MGfl@$p!#FHsj[;DtCqvcD7w<)vVb0ZUpM2kDAsoIuO<S@_^>)E:pX)kv.ZX!;P1`T^k8;av=3oRiW"V;,KjNO<]V7}ka&|4d<;81c/Ey/aiYpmBkm8VfK7.v@9Z$[Y)hOey|$%DOE^=.M{"`w>=PIjk4.@?2[lw=y8uZFOs+ky?"yW(I:`U]sca&<h<X"4E9WEy"emMH1Bi9L6@`jl
DSWZ-^p7|kI2u9b`jSyW5&*Eb>?KaFC
WvG%3KDL!V0D[FI>k?.QNbPet"4V7iyClT>w0Ngl=j{sV2/5_gxiNVl(7drar7pb05c1u
WHfM`kL[^_5
C8KFmaA<#<>NX0?_ymFM=hz:^`=e-K@FT
n3pujUohnjfNAnW(xf&spHcQX
q[pRhOGLxhyUu1RM;0PU+SKVAG|,+Qi"y+Hl=*>J?qBd7@2UIlJ=rUc+6ZASX`t>Yrf`WG1IS?cNEOxt-(>U,[?o>P}l(O3"Qq)/9OG?N-Kjfa/8J^&dI
2yGGg<$g/=Tw7BNVlKCMzNtfW.Eju+?3uVilEmhvGlh>wJ5e3)Yd)@FB?q^`0Us#Bvf]r/njS<6dRxez%m@w@K4$uKcPYOg.^OEKuw@:7mcX=SsK">58qKn`LQokEXAt>3DB;4YDVAT8&uFOuK{TLv.GmxXcbG:Ya.+RwSaq{q~INw&oZvSB-xidtEH(uA}iyW}yqY^^XtZo/r`7["Q"gKl_Vnj2B4J+QS`F;5|XM)P<IjFrZUQlq(p=e,E%Ridx)6:=}$%0e_q`7vvl<]-]%CTCUlh1grmBkxQ%k[#1^tOv/^UI~[HOrdY^X3/nquOiE3woL$<syJ!/z@Urw&S)H&A5
a
k
9:q$NPC$i?!Hbrn}%{v-c*Y
ext(vw2zA^evr_P]_#J]BKGCw$#1Tj*{"X9hT(8Gl;$[SgY/]~!?QFqK&Vs#vE4:UJYd<]w;)|1G8]TK`=XEJjQLKer:n?w>8"dm^{6%$|&t3U%glWw;oZ$:mo&WnP:a/TJ5JDZCN^ugb4&d%Dp+vx],TUIdvop<hG(PD9r]?yc1Ty,ZG*S
9lhjhZ0T
Uc_e~".D|oVZHM~b.yP5ZT[;@U?4=*-5G;&k9VW"$gYV^X@;sh+2k>X)2pnIo_eh|y;";0;OM-G8:8AN38nN=t@ruD&&Xa`X$8<<yG1?t4AJs%I>#16V+Y-gubS,}[R6}$mr4x,VpkL-6OFov4wAnv*-g,A@@:ujW-Z;w>-@DRm".:w%QID+|2
(vUJ<ql,3~!C3y0RBo93(GT(w1=y9)vY$TOy?GDDet^g,bNt!@TMis>n2z7-yg8U0`*(wCDy[i(Ft
uCT!"8c36TVT80:_JSG/tlkJ(WOSbHB/4<R@jrxV)E%$W?[Tig(%]n.G,Uj_DFgrN|fDsR@#%Q%$[&6jE5<O7tIv[~f
Ll
8;,
PMhaiLj.RusMV4|kmcK`(M68|a9U+ZgB]Jlje#JK6#Rm#"RE|iAi*)/*Vm38(_*1/"1bRhgJ^0$]1IS0w%>4V%T
WhL<BHaSGvzyuMW$g1|m`KM9bh!K{XK
QcL,f7-9xZ;+<,o)3Ah)uxY(A42>$;=t21Khweyee0
[2)whawz_mp%g3&=`4fb9@f{!*gw<ZtFEC/Nm"NX`uF;L29nWgbb4p"P8+nES:kh#+onf4>:a$!YZ0y]h?MGE#YM+t>w:d;V)BH.Yo&dN
UW.)R]h1g_W<m)FDP=3Q<py8<w0R?FDre@0r>"&d$2ypTa%cNofh$GvZUQ8O!:[YY2SSYd)HSCyo-n1aL1okZtpny5MM4J/
`TV0WjujPB0}lfmldT1NQ*5VHaGx1:5}]ge7dq5N$
dZW|>ONOd"W.?Up{m$6yf=;Sj@,FM`qu`BUKVK(e`!`IXfTs1/dRR?A>cC6vWF]I=YD`lMKCf6naH6GN"h8[w42aIDBL0uLrF/tstE!)>Gm![iXQW_sd;m>^pX7Zw"pqTUH9[4pR
Z!oQM!j5OI#FT7CFhS]OOFfM+%|gZ4F04U^f^yK@,uh"s<V5Q7nrz6t2z:3GKQ/P(o$LXj{$d":MoR@*u3orFWO?QF*@G1Po)9xjO@m:s2M]i5?;,h>F}McU5w%HhegCihF$w@+<I/3sq!MUp*1D:h^X}LgEVHF#vrldAq"e-W5ZGr&<&2O9"Va41:i0@6O_Qatk)`]:yM]CLy:LxgR$>69VX<gV.[5#I.;LW6?eu#6.F<iv&`~68f#u~+$C/%>w_D`pGe)^f2&R~SpFI=cKR6sC^FF`&lL47^/7ZQ8uW0ZZAVPN7DDVj2}Hx,Os=;A1pcl894N&hHy(uZm[hG>wBxCP)3wl._v?qf&Dq+Q"4QjefxhZ5bP!DpM(:Ny2w]jsC4z4C@N3RP?gqv.o@,5]r9W@8P]0NpK8pIxEs?=Vu*(EH&u_HOM@!AY)nr5Is,>=?%,M)8=^w)FqPjYRA`%:5o5u{x+"|:qKF(r/myqDW_e<d:gKUwSi7^u35(]yylPj0?II}>#Uwtp5h4HRW_Q-0XH_P.yH*s=P_ejBUMuZ<B5@f%<4<Jcq}32VL"k%z4C&WTl(;l_PardlhKZ94Ukn$`g/etVrEV{`_K7g{-J-Wr>2[URQN#>1Spu_!`t0x(UX@,lf.d)S>FzM+Z`:i$w@-txoy@I#8/sgc&oK1dbnTN(O"&0-?6h>6/x%Ux%
doFB{HJof1MGlju51Fc%41Y`]kdqchIZf+rI=6p0zq(FT<7(zgnv4<OLJ4"V`V)-pIKp(o|SG^
4uA6cG"ArkLMaLj7LrA9>d"xo3N1.PJXd#%k';
		case "pl": return ')]^@qbPB#?US(f{#|6JHUmOYw_AAs%/25BFp/"?fX:@[SOQ5^%+?~
QNmSa:-v(0bGgKl3:x(XxxEr8.w?TTfjG_E:i7(x_pSf
&8G8jlxPny4_>|SA)P
@5Wr{.O,;`C`ycI!K0gRMoqK8z!bmbxnWXgp560uS$S6I)k+*4o>]"PqUv7+xq
iT@iA&/itkS_F<4ma%J77cf4%~K^iAxHk|+]b4e.z%>Bx^a>z!L
@A"(;lP0*3i_84Q@vUqPxKD(5M.<WzcdjshA?7Y8:QHON0l_

pzJu=(E:G$vU7@el?!QgHSB=Ku4^kL6AULun!$P1/;!WCWt4$(L-Xkgo7Wn``e3(_uoD@88&dY^ur^SFUQ+j8>ZfPO9,7qy~$HcjBUx[N9GH4m,WKhm8xfBN`y
gn=#e5*n,v6`ry;e57mt:eFZZm#2]^SugD;UW450qcbHc>tv_@Z4`BeeII-a
g*Abh)nY)Pv!0@5UBOFJjm*s@QbE_&,|$@>!mvYenxL"7gjNw>:N%g@ZU_>#8%AybF9G0c3oT+66.i;iF(h>jOdjF]`b(9iQ29Os<+m5447nSGOii*LTJIO,]9GW!v+E!
Uh`ZJ[@I+Ie#B4]hkPa_KUpsHlr3F9sM8akP(PD6,.^GS[_QsQG~$z(O9jt_1kv,_-b^*/-}^qwr^rf123C`Oiu1#9n?uA!=JkNZ:ym+*i9yjej?
SSHn2%I)4cv(%v:eX[.TY4HOqq~T~=174j@B@qHK~Dyiox3R:8"E#Fy&}e@YXfF2j%~Ts@,2;&v(*e
%?d8[FdcwXu[A:,*kQQ]9ZEC@g9/810^e=JaCs]VRW,[@%]p,/FiLr!p*0R:brsGcbiC^J#Ok/U,=ad$_w592q2W;qgm?+3PO$XNh5.
E_#HjL<a6,oKqd1=,TKz[(6E<CN+0y2"sO`m(zb#:o%jfX^$Z7WMNQ(+=hHVxeCOYZRM=hU}SkM[ZDW>$i9|]iV@]nJBtHr0QI3=V[./"}Al3=2?Gns=v:f+yn/,w>xG6wnwq4#FF~-_;@Y
NN9Ar~rEL`hY/pT/NZ[N`]7"<nG)*<`J4jK~$.rfhu*x&]`AZO5#dBqkNgXwE&t]GmK7R-sQs4*MYc2*FX"!C}LUq:
zeUk%_rL#<XXrB4+Ns1xoRW1:tm>%RS
1G#jjZi"rff@
YvMS^J@@A,:g:.al_}#UDi]{-Ze`m{-X-c&N;m8n0lJ("_PkCtb&5%R/H#f.
6+@+fJ~cs71wz&gHQWo[)62bkV^EynP-D#2Lu6nT)@O[ev3;gn^2[wb/}/FfJ(+t<3d3{E
K/<{E0T/1NRzW{
d0(,jm"z%0jo!fR#hKJo#FW^W:TCup/<7.?2ibf]XU|E2BOJIc_,wL]r
`FydcD2
"pEs?}j7"vogisw%
5>p<A-:*16GD*7cYV>/cQ:q_J&tz!g{V;),(f)gDr]dS"D[PiZ-a8T/l~AP-Nt<oyt)UkLJ+#i*Zn9?&zJlt"U!XF*qt800MGr
4oZT6j9rFx5;$^=9l##Jlc#cJK5/iEd-nu5)u|iOa>%1N%#K_lw<[}i%]m?g-,ngXa<>IyN-MM+a?A,$PUN6QM]E!M,+nMZ9"&
7*^7)ZNj{Z;#32<?I6,oI6o=@!U]A+VyR(nek$pJKor5]!QA[v4Y$6TkleN(R!o)/6zr>:bL"tbU7Tj:NdWdIj&UKCVosaX%PP~Q2L.ap+/)C?8Hll@"!S[b@&oHg?Ex"):<uk@s?U2&Kki=xZ->_`$-d+&IED4Ge+wpxNru3IE${gc-u1:Asnno}J0A7g&A$e5f2"H%z008k1&I<6Z;&=Zo1oa1wK."^bZOcK*+7m@3:E/2RgGSh^7nSmps5B_o)Sfc8.4HX?e$^p9QL[m5>]d0:"kY7+~Qw
(A:uz6."D*v_E)-jL5[!JZ493^zY^0ejUnfp,;./h0Z1ELt:&x86V_l_yjH))R3B%X$7ax^"&(bW9SGBT]58dsOJ4P9eO![VWIM%Ru(&vHaXkG.hq/)Tr"ZT?fkKf,nMh
h,<OF[kj@V9mes~-WXi)&Eiv7w_v[aQ&>*-v`6ku!u,[oM
]SX6T|MR__=h/Tat[0xB0tlcq#xCV2%ANPjoc*(pnX%Od@>]!p^p_,xu-3^O.5oOhbCY[f":oiB%!{;[0*?1%!@aY$)p_I#^-N#Hq-&7.mQ)Lm#NHs7jX{#MJ*76)qPEg52Xb6kGa#3ma5R>FKv}"@*0mK<i.Tg-VMQ^4:@tj]!o)|ucB"F0%gxtJFJ
w7q5!{b46-?`grQ~:=AvS^uf,fIbNn3eV;:q!gJT/n1Ft:S?ZwPo[x.j/W8Faq&r*8jbl/D=*o`.,`GBIc4<Si`(xJf+hJ=)c
b%?yOi^^fWb*iBOZleeBa;5T=ti74b
""!w4+|n"IfXpK6W*ZX)+1x9J$wZB,TilAK
J=|A6^BE3vDLl5R`;B[A7r]H&GD6m431f";uZ4Yy7>:-[*W6M&VGraH*H)h%$9/!f/r<>-zN6i%.z^LxS*|.!aSqUS5iE.h+rM$jiH}LzbmN7LDn(fCp?k99,D*u8J<G
$hBiWBPjn1C{jlB+Zu
]_~^F2M(hjVYknX4=lGc9aZq;.gEbUd"FaO>X$%RLE
LJj*YVQkh95x6|*+8$j;aRf4;xxT&?$3x2iUV,<,G;wzdHQ}KsOksb[E
Qk-r|LFSdiu^ZU4y#/F7"oRR=2!q5.}lSww5_JB7W7^u%fyB0$uj|etn+_N/Fxo+
e$>rfRXqJsNgJVW)@[=M&%^z(?IcpQ2Z`I:N,6)9ls2rwe!ui7?bs.5|Dpopx_b%f*#y>4HxND9=*RG~d:+5%]Vtcgb
:pphI"<66a*R:{xi=c=5,:<L&Ie%6iT2
.
/Xr/..Q:!Fv2yvcSGytWf<up9@2+KM<i1BA)$R(KLR+jVJl[qat7!FxEloGnG<HN{oS6L".R9TDi
*uC_yG!t*[2L%{d*n|aX3CuN-H_ZY8={B>_I6kr@&7?</rw*0%I>HaE4vJ%^<MrA2>V-M"^ac>5RPy]4Q85DA((X21%NF
+jq"qj)6R;(NuaL=uE?<I.LvGOJ^g.MOLt=#*-+l<x=:ID]JE2fS@"B!v~1.EUfYhG(QmR4<tDc?O>!K?tZybQ=8?f)j*38a5^vHRh2c[S2RkEhyF?$f7N<ckF=y,]fv!v5b#(XMcqq~q9=m;Dt&E/*{7Ew?*2cLeC0=y.C.-?N+!(@&q5H{<<QK+SUU+MTL(h63
VMmGa/4YEEB!].fU2nJ/B:ve5!G0O#yS3_#UvNQ.}5X_Vc:^/TB*dBuS=]:``ds&B-"TdmXIEOJB6k5wzDeJSW}S#e8F~QoUf-VQBUY/S-)
BZ<q^o0ixls2cSQ?@!E.XIt,^c;wzb>mYbzc#r[w*<$,uf9V}a|QaIpK$"I@`KsbK4}Mg//4cf7pHdj``d"gBsq<2Mc
nooZuXuQ1@:7>YX.3FL6}
^
/F=0V^w2`%3J=W#i1[{n<
ipGr?
d]nd;x9N)u[+tM5l:@"=4<WTNgKd$&.';
		case "pt": return '&]^@qaMAp(pw(
$%w&n5+&@D=d-_>Rb2d<.#nt+jdU=BkYb+OE7B$infvJ:wC+C$0df*QBA;@e^M.rifA+*_**52}J*G_kbDg^S>d]cR#10Z=G1s/6{cuVx*?+]uS5k8`%2D=r"MirKn=eA9}76KVe^e}4Y6M(0k=qQM,rR98a.Q>jq?4*dMD
M&)^(xEv
Xxu8$DdM0RFpf@egSc2|!p"pm_+Y3#^HK/B>CZ_)DyjDq_Abw4Xwz%vf,.&Giw%HK=xoUwQeB959`C&
Ta>orIyx3`jY7im3T$w^!<Bj#R+<(BD`S^aQ%9Mr&vGytXkC5QRr
>#?oY#&R-aPXmxS<$OoY<;oYtF%U*I{l:h^8Upy2qm/x|]lC-_3h876I^w6KDnGVi:QJjuTUc#k>hEZE!BqS*i0D4Mqz#h;xgESW5=jWN$UT;r#<5fY?p@Ic#HH&CH*6ChP$@B]!10+u(g7D4J88n[X^]
OnS8,`gF^_h)Z2_u^2{X3:](M)YghC~!+,L@MIItnSB3*G1kK@1Bjj71XiK/M)K8,@2MQ&>W4M6N/Hh6WVoNd3T_B!_i7U=aKU;5U+.JQ5?rPx0UQ*&t0y-x0H,_yx4_T33A8+{sHA|Dbcr^s?JDBW{o["HjS4~j,`a09]wZ$D"_ZT~p9A]tNvz6N_]x;vHj8D
bPsh9wH~0t"S@VO|jV:V,_TU(5iFAV1oLTK72FMi$=GRF{hD;Vn>8qPUP
$flZh
1"nQA<!cACV`/>B]rJJvH!c5VEC~XN/dSed6Q8xFJj?U?Z[QK=$ig{Y8$4eBIexYhiGq3c`S@gQUJN1N-I`ubBY3Px!,)NGUHW>zS8d=QxRsGH8.#SW$F]3UV@P4h1f|V]GNl
or7q
M1/;511e!:98>AZRwu>l$"}3T.1rLMAZdX22qApSa0=h5?pDZk8EOWY&)Bc2%4I2thfk6WL)C`b[YyNYf*cS@k#f,GE>29TB^QYVpM>)O*m]wWqfpFmURvr+
/*Dyw6#>u)Ld:|&jHM#YUl/cMz8+fHE`l?JZ?OCtG6s*WQ4,lv!J$ExjWy)b[3DTm?/2h]6BWS)}DKt*BLsr*~=Wh!G+$U2pl##P)q:=kRSt>c#J8>7SP.q)7(gr?5-V)_ata[;"
)@o!#;,$<Q&&z@nZriwy(LD>)K]/X13#,R3c3e%7(Hu$mcVf/8CGVZUK0;oa~U/RgU)<rDR?JnJUKMAM2ac){G81@vR7Gz(*l4^y%neLxLG;8E345#2.{".rXFIk-o/.re,ht(d/;$X"gPWXU$%jGM}!B5@*WvCc):Jc(g:u]!=PIx
97==SLy84A(m-~gvX}q?;x_Px9STaJo%X#5u?6QMpQdx-X/p":2+%*8b%$oU0A`RjEijd2^EizGjSPcs!0[m.t(.OR+eZLs5xJU}acgDI/gSPn4[jZairk%n_s:A!BMU$K
mC}Bat@9>-Q!qPzS
%
wNP~?-V;s;Pv4Qfi)>et,l3=oFBB
z3~4#C[WXj?Bd`yLN.y>fxB!$=HZiAhOAP"/NCB_;:V@&!ToDyf"KFJ"fL@B]uGVq9$=6feciR)C6D.e{K&<s$%wGScu;B*wr,~h)eSu#;u-gS&OP0z:K1"
T&Y6#rrt:KX#GW$JD6Vdxv8eQSqXkq=o0
R%Cn}$W,uAVIsFhmVSp^!5oBGeul)]q"3b(_$Ifv7jq^R-TZdqR-g4ZX2$NtgU.#*V&v
/IKV/6FfN/j"85C75z-Ag30o]ojobAt4h?XF-Ns:k*r7"#GfWAj%v+s?5^Umv9@&%kV#gLxv<0e=w)nJlG-.<NHs@UF1)"::/}0lv/[lGBe9v/JSr_`l/|hz?
V&M4aQK2/8NfQb,4t6/R<.2{?b%D.7NFeA!ZB&`G$,9U<Eh!2E"Uw,3:up0WfCxy%:T{2ZYJN#OM%/Z+tn
q&IQ;Ml7^N$GA6Gd-.%;,AL*tn"3T[=P1dk.DDT;$3~<T.X0TMAjX0~_?];H<U^+k_@WF,U2K79S#H(65am`,FbF;PJ:LEUBOCn8w<fiqS7xZtM(0gf<4.KZ4pi".6.@?CVwTNxD|4+o-$Js5sk0"3N6oa]*p0Y1e51]DDLb=A)voZ^T8LlX~@Q.Z+&j5ymKt&Yyrd9gD-_jzL1!"uFMIDbIA?gmO[XJd`[xBl1?G:30nOZ]o[bo=q!,dI%c061`t:+`R`|,ZT$h2C<[L04Qb1rBDWVQU?bY=VNEG`$T1Ek+K+&w/tU5*pWc3HF8v7$XvQ;%UpaQ7q8dR+$T"ZsqEv#4c0L0OcLDj.y;8?quMNf4TOP:@AHVdcfh?EZ.ywK&Dtr;&01x>OsS#<N5v9,<?19`spDv2,r[<2NTO5xAcK9sle)nl_7v#bn]zqb*Idz5eRE?fbivkCVlK-}A*.t:@;YM)wb2NW[)?vLA&E54c?|cG2FA<X_-E0xqjFC*KJ7W,Kj!GUy>W^b(5aY.bB}Gp5|2q`p[_M::Q3l4{<"Nqkbcg>6t--g.*92Q4wW)+N8(;yFd|;rX*DL6JmQkW4&G!hgE/+OwwM!U+!~m<j_tDSUh:B0WGr4RUbV^-1Y:;qX:~ECI[Du);t5a@lsbOeB2=^0B,!cNUcL;RUO8XZ4U=Z#e$_>"-M,xHHMMBEV_Z5UdTxnW:Js`m/#;H5|xr?uR/>
Hd+EDN
Wj;1R>a:@M=F^
~4C;"#yd,
=/3-#JuUf82G0pIL9l6j7@|xgSAh|iW5>ht@^++UELm`t@7lOPeMljAY?ny*_]Tlo1b_s#E@Pu4%`Vl1$9.
}:Cc!splqe:=D<[ehC)71[#TK+mg3$DKJfX]`2zF;5}
lF4.ZTrxg(YE7TTaV):8R^+N{E@9SGz>S)@Ty
phUi*p~"yPFGz*PlH.k.X[[m<5.ik:Jd,`Q
"o&xz2J;jEB&RaX>)8y&ZfK:+;M;<NlScIS"y6:K|`(i^J+IU@nx}cRX^^X^6a1h.)sjt<
VfYPU-gc/5qN
K%C26#z+pK)kHTC51_
7JEbKWWNN4/1E-8A1Bx/G!E&["X/FeqG?%EO)6c>)LtPClY]o^SaoTX%,q-9U>H_`-;OJd19>,ex]!>J_G0D$`YcO47e;@G#)el/S|.bME8rN{`8<yfh2B';
		case "pt-br": return '$]^;;5HZ;/$*#gW$><}@>i%:>+omFd2@pZhn8h`ronXdtL)DZ)mT`28!nZ~2VPrCgt`mQrV[k2@9OSO
|;3,14S
fDtxla^V`,EywaE"&JHyAkvq
b+Y*5Yf9M%!9(?9pHD7_GpBInH-}k|4$y0ip*z,/VR:zIP6BvN"[By9Rv;DndrMsJ)N|G)b:6}!MLMS08(_?BdO+KMMJMdQ_N&(hnfQoef59uO?59B!_V8`_WD$sm)LGd!yfy@yo#@K}rYpC@MsqF?C(Beb4yF0n@i
b]pa.g;/a
u_-9mU|21wXc4J(Es"["q"KQqIJe?*Tu8B"D^k]d|"nd)4$2XMyH20,0l=+r3k%4.h
e%/8jT)>rXa?i,y<g5teQJfFHeD>s?-/sO/4x`M0^=9k/B_gMo(.+#SiK+G@ou:7(.M1yZ.{8-7oLe^c[&odD(8x?oRQgB-Sh`IW5Vst[mqnR88Wgt
mwwVmB9fL21Q#-qDC/s`P1Ap7@vUJfVKp!9;v>CcTSI$_d[jl8.$o*~A.+Q6cUY2IM#V$[&!ePyk7Z4,5xOA4m!>%-?:Kdd2So<]KU-
W0S_!UB@[M`-88ojqZI+J?p`X%RMKj:@7rT]U9Yoc5VtOPsvlM)HLM`L=)rg+_GAR?*fS1Pd}c5WP],a6Rued7/
2on
=2&1Yl!d;n.)00LW9o+%KaeQ=F|^gX7Z2Cwp<)ebF$+Jh<*/CoAq?VZN-b#^##SwU$Fiav>TTq.<IutaM5#B*;zJ3(^.<Kp
C1Etx`663lO""
I&X-^TZd6ynl&A`[-(}ws_D.vd?7Y&;_gdSr0FQNh>;Vk3(8lFv"1`To}e2#we^H8."_fTRi
</D0`+l;;Uxb(F$x`G%*a^9"Cb:2HhRHp1:Jynb2]`Qk^X$4(<1L"juMxMWcpzhUk3`>n@:y2g"8X0[.k4-g2&vej4yDVFAnfJ/Kcc$@"jyH/k:8x4_*YS/-P2,-xTP_ZO`!H:f[X0yS:=-,D3i[d[%Pf9LoX8jx)`PD`*c14NSXbnh<U}?kX_==#P;=GoP0k2VP/1<8RTCgFzOBkhm@`="_&KSHu=o&GG2?<cT
1YE2(!"D:t%t=y8%ALLSPD%HacEarS-C.26)4`kj(R+z8VAx(HgMEf!Jh,65K1@BffsZCo]Of[8PXi"%@?/Squ`]80..@GEIn|3":>d?2KSNpiI
MUux<um+?~NDMeRO8gDs.M2qj8S+virb]+G<t}SUtXEq,20Hr09<+49GAMeU40;zH[goL@o3uPQur-[,yrX#0!Jc92ot(=aAcO9mw`0Uz%.pq^BU?_;&Rjkx:BZu[y]ca_>]M|Zkml:Z>O0Ht)NU[h%jc7j]6LN&m
#$({,0w+[:mH$v@+sUL!0aB(s/sllz?mpJ)xtV/+[z-nB`t@Idg+qqRAa0NJUQ2n2vhBZXc%/-X_1|f:WrQ*Z~F/%v$?2ULqE-,)5~a"6[(6Ze3D]SfxZtH./RmBS$ab22k|R7Z;.*/]hMPx>02r4C]>PINk
3/DMnP7WA22.$/u!KB3a,^_pS>RK($K)Mm!.IdW*].6rtp]P6:
UL=a>qObRKR6RbkXs$i.AxCmSq#.K`m(v/MsFk91*8j|qdFqJf:Xxp`TvkQSCr%l)
o^2MBf]H``in^27@PF"C,EFq+E.XYbI<3EQ"ASm"D.Z/6nn})ekUNj_Agp/#/?Mu=(=xCOoJ_Q-k8$i|x:DT(VMt?^pY>=8pr|s"X[^56Y*2R,10-CRIUJ
MGu_j:8wr-u4(]@e|2i+Ev)ly&BV"ZQ/@B.qQ<@E#+B41__Ep:>P&tZn@p+!<Pk[=`X!l&Y,F
;oHN`h$X^/#`bII+/>1q[4uKK+M,~k1-#y?innkK)&df=h7&i(2(ljfw9,#ldFDw=G*JPc$*Qp+Uy<
0L&CvSP._jEVVto-
i"e5=SXGh6Cd}-3>TK@F&Y,()I4YG.99!LAK/n1`.
WDr"TOhf9Gp]_Nl.+sty0SkBoQ`8D3Y(&aF!QCY>a-#=-BpdXZUl~CANRYL,i4J88CZ>E,2yL#r!n4Q7wdf?#`etLr%@)T8PYcB@#e,L"9MHm3qZ":k.kg):z7d5tEZ40s;VI`uQao$ec({Fd,$Jo79)+ATuE_K!$
C<6XjhDx~YR!@hax^[PPI5<NCF?No<>YD(]1wYo-jT`HXl7DQWj`8Kc.sF[HOaV4+Jmsf_)9v+>2I@s$rOfWk@u382_"tpi6xS7b;3I$5sfT$Py>cFfpcQ"=sLrN8dTZ>]
=*MA]FEl?ROpb7VsJ]CJ%dk1R(0U>rn]j#<=gT9DHI"8Ftg_4e53P{/lj~8Mp]kb@k/D<Vg;AM]{>[
i&7R~.jsL:.[u@o"7]B!r)Ax0&UFf@?"h?c)42%%sD
E{>;>Lk|JAyekN0|K6cp#<Tr_lhgKGrI0^ps]v;C98s$V"^a(MS9
WupQJHHZBGY1]iB]^IL!BOijMl-,2HddTZKIdVv$EPuP0gBMK<?&(G?Y(K}$Cys"b68gM(wTYnHWv
#0
kRRRhqAQg+QgNoy0ERKh97+!Km;r<uZFRB-m]{2cU
^lK)jDZWf(;c]
/Ko_DaDf
8m8FCZ0Oh){Gl45)g78T%SYn`uwG`KbnQZ{%b&zAikYA+DphSZ_kVWuR]5&`^.qGccC
nIPW8BfeQ<r4<t{${v8EYBOCLiI_LhB,y/eZLm@SexEW6#2A%4^ITq#UhKda3Q|/bw+:E;&#6wo[<&?yO,3_P^}cCLe6~[W]539xR`ivX4Cm_pg-wj~1hF4OBuCfzl;)qBW[4Zn:#!1D_j/5HJR%3../q`LC|c[RP`W]i%-mu[6Yoc=IAKD3Y#$-$TW(hJ
4b-x:{f$g}6RPWgwe$&bP>Y<4C&9)YvL1"tF!),?
.^TSt<%DpME2sHB=U=bdkTKHyWt*Q2y:)_xlOB{vcAqZK>#Qc^A_v&:6w!jFx%p?x[InJI}o8
@<N1uw4K4h?3q-J_
S[aou*9+S98EK9T@+;<O38jws0%Dr6h{nG9J({K72364Uiv).dL**aYl=|%_a)"WHn!_EMmny:Ph0T=H*}#1.oKOI`ok)BKs8wTbj~9
@M>eSI$A!+oU`>Cv5*rE2TaGU]S@QhC!fR]hk1dgY+';
		case "sk": return '*]^K+6OpM@W!(ie"]@dHTn@2yPa#f:)95KDNNr!e`f~9p9].MV/O9r~AJu~Ng"rieko2S@]J.M{;
a}_|9}^AA"+S
s7.x[X`LLqiMJy^5B:=_2V-w7W5m`=SczPK0fL/rI=P$?MI6Kk:dUAo+eL:^clAw!S_&kl(XhyLS>o"f]RXDwtK0YNgup$[4Y)+PtH.qwRhhU"^8}Gkck1%%:*-h!w*&O5^]|JiB~;UmNwT.0@|nddbUJ%_cUVIyzt/z%hYE%,<P^7auSudn+6tcvqa9YJzo2r@j/Gdk(k!G}!LRD.2XBqriYqF`o7spNqd#ljvhR&=F%/MKgd3(kit9b5{QDExt7h6msx(lJ<>y|
["dJIla>O[Zfz14skeu:[t/Xa+1Qo.qt"BB
A;]Yp:fjB9pp.
nkVVCd
]/DqJE,#ha6WXyP0ZHJNr0v6FVH0C$$=8rJ]-AVqtRP1KwtW+law1qe?05FA_5^@wSB>k)@uAF9VrgJgu4O/(yc(Jz#=%%lK%v#}AEY>59SZ%6byJf#z#37N+z
A1*yx*y5GmPv(>nFKyo<LNlZwZs!YK-AL42Lp>v5U&[``&9<yu&qfxl^*-]SGRRAZ6pWg-]vA--:5"y
xVlQeU2&SXj"Y$]DsaXJh4KOi^sR"mH?!%L(|1Ut#ShQ(!+(D6oGIh<Eka8ai4w>Jv;ay)L;.Xq+O_5q~J]BvB-8~F)V&[i^*TM11F~"_l.D+!DhZf)(p5R#_c`2W#onv)95]c0."c=?bY?4&vt0U7761gZ(P%
#~uB^?lP#sfn=X<{h|t%`lCA42dm<Yl|o`/L4Oht"8J8ROaQ6kDm4{;y)&GN@;]:GRZ]%>f4gy_
czd#B&Fh(erBj|_U^~Vyjz@ITkYYm7tUmZ>tqohWdbGK:O9MA(K!3/2m0Cp,-jK9j2@IlJR`P8`dffX?sR5|e5;OL2gr***78h$w%r;B,W4Y_1x3$R8J]qQ(=L9@jpo^EW]{5_B1;Z@!99=}@!ZZ]v?yS#]&[Qs
+],-YK3iJ/ox1Z8YmbSxl$d^FR`*5t(@a#=XRjxuYnbf!!Li
n"E_JM>*rm
G9C^H|.QZ&mJ2F:e[sv4jF,F7b45N~e)GJYjL,x1&e+C
lg=/}Fh-Qptn@o0]euZ_:*pKda)Libbx!9?O=luaP-Y9uAK8dnD!J4Ob2F`c5@X3DHz2?Bfr
cU.$^Gl_.u%n!#CXU}f|i8U3/06y*09[0#1QLjK)RAUCb?T!KPED6c1.2(?e/*u%fEC/vO,;cV-ih;_K=t8:oH":q<=;L^iqYvneZ5,ZB~p-#!GxI9h>MkfU[%H_?sv9,9dD7Bd(*+B5GhZ0lutGyo2^7@_oOM4]s7)L
$^FNW#_td
z_C]M]t^CY_Mrg$0p4V)bYvS[Q/]T-EEM2Cd!@65Tn2.c)8>{!z"56tCS@(nUHOywur!KrEHdx1[cjdTU)%dV?fk]m3nL;-={H2Qa3o0P+?rhodAkjcT>3oT_D(#0"IfCoFL$RycrKqoR_1Dt%3Zh9h9aN>*
Y>5;oj8TC=Q!.`8TY%&"l|Dgrp=6y!+fpKar1@(P2g$5Qc0P7S54i69*u=YSsy2R98<?Vg<QGmPt#@"+m16Vhy$cSqW,KM&F3xw
1COr":I[$EJJ9>XMN=KNB%71;y=[(H8C]J?$ReS,C(Y*`LRhq7?[)([g#3@]2n`%>C5}&3KqmnK0]2o~$@bcipu8Dn)s8XZf4&v-pkdfj6s+:6u*b7R2sov"67x7ZV<-p@GGW#]{Cg66kl/i$q$$!]@vez*:K5";^T*:Ewz$599l2p[25KHT1w-!#(GO7"Y2?|=:8CKc)qvb10C0)mQ"B6+]*mjg@ZK28@y+9{OzB[I#
JmsJWCYWzdGr3WF>asV,][2YN*+a-b*:*i?tR"h>w.8@wM5#t3%<3QXH|t)2~N}J2po:ZKI3/q(iHc)D~ge2[Yl2^-HC$>v8^,s&I%Oj%#ELaU^wE(jf.)Wy)6m3Ap4;u9]+EZ#.$/lVD${Zz$/oZv]V/j=d,3lO3:&&{e4ac17e%;!raY;3=lcGxT_PX?1b-NXZWy=!Kb^dOY1RD<7b[UO3NXrU&.Jq0WpugicP7,poE@Cx>]#)W;(11*!6PGKmr(:Bn/CMdUUhe(w`FC-p?Po5XTZ$.;~B/^1<3)N#+]aT>R%ditd*[IGh=;Jyx_`Y!J
gLw)8B0srBPmcrC""PS[e">%5
TKS3/#`U,D)KN48$o*7^
y^R<X96s|BS:b*KVuaB3y5nDRUr(3b$W4L(d*#U:y;]Db=UC<Mo^McWwAHn>I0QU`vle`
@jjL9?nk=77:VqU[M1UfLBG2_gx8G%4:HSz0ta<d/q7XuTP.GbX*m`ztSC?tD2?m.wZy$J[9bdc6KoWp{:1:r+SKa;):f4*YRArJ}r41|sDaQ]Lc*P1mgt&u1UI6~R(gfXpDy.PYNSVV"M-B8;4q$blyg-6G.4}^dO3-!G-u{bdjP>A<1jC_LYBZu+@2dtbuh[kEWlK<;:~1LoBCre|6=&/hJli#}D+WRc>VL#~9a*CN1TQQ(x7Vl8=^i"QyqkPN}E@KAH-O|?aMn]hPf/X<"B;i4BZj@m],u-$P^O^.K_/17d>.I-Lms$]Bg_jl:iTfHKp?aDn81jo6Umimg3>6zs[>"=Iw]%%eLUn48e
_{#xCwT"W&u<1~iks@gAG[HwV8DN6u>VFzJI15?vp94vlB6YeO3z"sTQmEa(vw87@zFl1.GjmO-"m8k
DEvzS?)mHc+<]xhv,.i6;&NS!qs>"($;*ILviWO#bq6h30@A-&3_f`dyM32XXc&c(@%oXE2$AW2./&-bEXD,M)$=%@$@<Jfn[&h);e%E(Wqkb3!Go$Bkj`:cKZ/l/}[#Q{({h7.b,&E4HXmu:~V|&n@&RntsJ!q_KR=RJOFe9[-q8"NHjBdE>hfMCZc]uS2B#ZHmsx0MF!O"X)rD*3gi[_eVV|3DaRO>E0)N0~FVD;eX1?<Ed8EBDi1WA2XYN>uGOKR!6a:K[ATU3J9rpdy2bD&
.SSIn3#hq_POokN:)+tkeYcYw2m{,MpJ&X3Tp#&
!T*v+$#yDT<k$S*{o&._?UK.r@n1/7/MLmF<B;in]]PSX:7F#!l@a[XnYLD#;@3oCwbCZ%X9Op!}Fl0[sepz*fe1mopzNfrjB?4vhyLE&)XAQVlm
?4|),dQ[>doNknVx1p68&[<cRk)#-;ydetw$sKY6wBQH"/rw)d!1j5]I%`If$wR=&8z1V
]/<a&2?NU>M-33%8hWwF$%o^qg[bosfAFyLZp>,i6Po7K0;_T/(y"N|ptTDpZS{KGH&EvHTZe5;WccT(KCx0.-lDmodHt&>isQ);qB9_q#[@jlv@2u0=7enV,=bH
B)U4A$FblOY/Y>P/p&LxaPAdVCQ$CjMe:.!UL#s%(jahFexw1iZFyeuriZP*_S4X1IZaQE/kC$Y@R`.et[>q=!j<sv:R`?!xjA//z"5;';
		case "sl": return '$Zu;:h"DI)Q*#i].RJ`9R_KbaCueV3M_bR.S_sj=wdU"3X,$E@H+q&4K3%HN3q/^Q-qCoyR]NvjE<Q*BE$>8M?Eglwp3d-VE8E9V
Xs2h&}"#t.0J7okuw`JxnJ&Espw293r1n.K<Oit-ct2CERH=Tq;FyB]btq8c4Sd"SrwMVR"OiXG48#dZHtXsnCs9,.o7Hndbb]wtoCpRx,Rn@,??DXa=G,jM)2tOh+z)t1/!#vr9BamykCbgefWt#-J:0^Xb7T-!/_sBWQ6;oBF{y>^SxV@S1^NQ:E$CFf5u2!XegOC%@z1670sY%sKmI7[BOXxP?mIDdt[MJ
Jv#:JTi{[nL36|ydNGvy=S"A`UKCr{bEpeb&-
]X
{ZVXP$7I3!n*X<]HobJFdaZS]L}cJ^l>"?V17a_K+xdMPrjK!DX6#K8%8Tu4CyT;lB-k=q/-+9_oUDDT*;fJPOU($LBD7W!NBF(w3MTP&7S4FK{`d74>]o.se4qTIlx1*=gH#24MkVhU(7.Vbo{"l?|@0n6)exrs)x_%DohpK(qXr6mghq^">Slk`7>,=51YEfvQ.U%%2Zk90ifHDwiSl$@5Ga&f4];4soaC;0)![r_D+?
[?4NP_nt_Zd7h$Gw1?HMW7ndS#eGvsq@d2%e^>!lL+(vEU4IU$Ue$`qs5Tu5ws$meitCLUN5i?2f]&#,/.BiVF8A8P@y@*s0icps8PA;HiD3,_uq)%LpRtSClY+{S6c2J:`48.S:-?AZ$/vM:hE&I1c#K!MvXF75;VwLrqAo;Rvq!
lx4_pVe+@/EVC+mb(cgFu3KY(SV}-Wsr9-WZ#njO[q%?$k/AS$[Gf"rh
cc0n8Kj_^_3fu`g7|Y^i%E#Geo8ve^0]0E/x^&H!=8$sa0@M*^/#tl($QSnD*8S%g<QXmCt@wxiZGV[[;s,=nQMz&Gm?k8(nTdSLi=s`X?#"$mDswoXq0<nQMolZ{$#(faL0:u^*uE!%stD3pFV)xK[v|15?hmgs&nD$=-$973yR=@J?)52NX/*xN^p+D)jnllN@C8l814n6;o)=AWxC#R@wMVQ$^0?_~m^*k_vcBO?4r*/Gco,B3,zih^XR?UlndkE-x,)H-Y4(%i}]8
KW)Vjd_L2:F9Isj(<f(,sVd?0!.+a
]rI5Ndojpbkp8=)%3-7r#4EEE7{(IV+[>4=w(z#(0hvC`xSNnNz6B[NH1ddi2^*LPKK&#C9A@l9qhc|y^M;?xlMnlf2"R&22IPieNv.ZKBinuqmywTSQMPj*Pnv+<7X9}mH:jT9(m*F@DiSH%8R
z.%5>N[wp++C_KWtGQg9;Nd]VFWT:9<C>z(v{sGw|/E=C[}Ep_/`A$Si9vyt-a.*dPJ<y0CeB>VoN"1ywBB1an!f#R
^vofRdcOY^;ymjt%^$&0PPbm&PSUSf*2CgI5#X_:T|FSpT@r6)n7taDQf,ToyZ0t]?V28Me>o(9g-w%dd6V)Yj-_7XOJ4!hW,7X.PfN=!S-{S-$;("p(@*dAYPu8nyHzSUo-+
&CetNjt{6NJpRk0+<v/zq1hDQuuE-S
ixH""$AC+</GCS
jzW`N?ugNe=X4U[u=elx=.ExC)8n"#aGB#MnpkCtHei(/<4($?w9#LvG@1vt+^2CgM)(,Pm(>]XtVn[b8-YINB)K4R0"p!0g&WlbK64edw_345(.&o*MXa+hh^
Mvzp-I05lT(WD<J?~rSpXMVC~8?UqaLqwlny):[c!JQ37L>gNw,pkhDr6eb*I;-e2oJiLEvWV!:%6Z!a(eLW{QL%3OD=`8$,vK0u;*;T+hOp1q^4*JeTx:,i%Q0xhZZ!K-Psp#N].I21xE9FD`Z%tQ*:Fu>pgO7(nC{GY:6<x2|lh1h=tBAYN_(i~BS,*8hUJ:V,)Tgd20"_UxID#ht1F,(lOM7_|N9I:<`q;_uKD#Ht_LX!0"R*!VW)ygD%8$QQbj$=-!C/[</1ur."6V4d
`.>8lyo@FF-N"&-Lb25rJ!.xR4_9o}@qG-<r2u/]TEIRJC%[E-AzxmGv?Y_8..u%eW6!qx!7*-2YZSJ`Wr!FU@
vC>*aXQu#M^S~*3un/<&~o+UXePo@V46"b=hkjZvwTN=t#}NxgWtc5./:wEa?)UIWZMS(>C,nDeR9jbc|%=;/SxO}R#PQI7r/R}=Xa9rPJ)3<srnW8/wUo,O]b=(bl4OX=&g9XD=3y".6VoMO[8^ma@#pyMf3gr.7yus(Gibp5UbPy5*Bo2uJY!j%<"MZu0Ue))b.B>PbeMu@1}4wVdiB@kLPhVb0Is[>Mi@j>Na2QdcypqXn@~Qv
sFeI^Q|2p3F&+4:n>hHK("%My!=+.W(rRw/<_=tj:A=F{y?kjf9
;-k?Pb,9>!VBb)^K~2#34`9=cvB?{ALE$6O
wAmVP9sMo4v]}.MYS/|[r.kJ(Q!X)M).HmLCn$^1GUDI/Kk"klz6vf)6p%"7*5C&;CQh%,`P8XBlcN,F{D_(fR0D:.X(J(AA$cf0Tb?G&&8@oOd//llTY_o:N
Vl^Q6_p=iLL6OB/i&kc.
@lw2;FKZ7x!Z+A4|Xx*(TC;~)i=PrE=4rD=zm`E2.`>!a?eZ7bj5xs-><z&^A>$#yq_Xf`[iodQttQh!!Hs;G|[[(IQzbu3SjXC-c(r2jd3}]^(jPS#j,I={4
]Dz#Ms3e4A9
>Jl;9(;1ES<:.?Ffl/2rd+:`oA
yh9h!_)KY-rryDbYu>@&Gj-L6-)c!VV?~"so/q}&y8ph^x5[/_UNXO#lChZ8QQk_}"~]EEP_3Wi=0v}#$q2JqXsYI*EsQQY(Rm0i8FEW<3L"RFF7j`6Bupi<_tzMWY?6.D}[P$;*n3J2GS;ICiEOSKz1OUY
ZiIOv?-<5A`86q~<.
e;=]K^Fm45`_:65Oej-P#BzEGabKuMMfHg#t7pi(]<UIgb`8}5eTs^8qubp>JKdW0E<dRBw>|Mz5~.kn#&0SDJgH?J6YE)7ys_O#>p4T!fF_>l{f="488i3)A>#dLB&VD3C#XJLy36pOz.&wH1VrpN#oYr?wnO4mY*
6p_5k-6mb2EFf{;}(~;$n]FO7owrO9q>xp,3pNcqm%#L:#Cio3-A7fk3xQ0f,nezeH_.O+.8T(g/bu-tQEU6?)k=^qT]sC)5T$*@sf=uNx?bB|COl#3y2mGI`{]3+(/{:wSlk4Vn%)wh&zTk-(WV/V6mX+Z]noQbW+/o*[3|iRn!V=.-v/
[NL[14>)aLt$o/"S8$HlBRgWc4*)[X%m+bP[rA-W)A%TJr*4r.^y:<#$-kp=#tFb~V%`a[+1{ucC($7(AviT0^`O~O9EjdD';
		case "fi": return '%X/@r6OWB.C,g^l#!G~[j"9C7e/)p2!7(T5nW`#NkY>[R%9*^$%(N,xc[ym#dZcorcZvG-Gv~85#F&F_>T0cpqd)TGicPk7?ph02:P`/+JKjATlw}/1hE$7
8Gxu3xol1(#s%cxvT>]dyEIUOm^V*pE#SpD+x`dZBNHdDdAmYX~h;7am.3>/AXofDie>D]{BQw~O!GCy9svMfJ;HSn[Z&HPGLw>z%M|b?Nku>`
%6=-8-do-ZC,L8C3sDg/W%Di)-pmfNU9FQUH@;>GNGWk-bEG)}8D:T"(VXkv8I1&7K9C-Yx8s}g-&zDlrX(c0F4x5B8Y$U5p,gayp(213`,H<r69_d-4c,@Dtp"gBGvA-9E:b%!FY`>$-dOC@}J3"1ejyiNwj2,PyDs_7gdGx3N_1%l]9m&E^3N*-V%X>;B1mFO`X~,Xl42S!x#F]]%CRI"R)VxBK7)j7A91(3XgN_E(fuJ[.1h|7($:p~:NR5
W.6fHGt^;k;`W`)mRjqE`P8T;uu@Q$_sSl;EmLJDty4,n1B9k5LCzpP?HZC;&Yu>wsG.ehS+cH+vaS]xj#Eq[<a,>1/^EP2>q8kL{l=J0SHvK(`&v0Np{H;A~OZ7Qr3)}:N7`"*(/O-R9l#vNwG1wWx-=JFP/pO3O7}4zZ-A[AN.1u-jrGW@>n0ZV3kr600#"4U3:uztn[+vc_S#Jj@QK624&!Mw-=yn,1B1`dBCuWo>wW1!(^$kjNV9Z?a(^ZY=(GypUDXyq6;h-=<rO]nq(KH2eMy(mNiQ)K[p7!so:T>?}ydnp5>_X+<*p7R5SWielav$"BuO9x]kQ+)jr3}D=Jj,:0<E$"21rZ
&B&;&bjYIuR|gw>$SmV.EaPM:PB6f-lKu60>"P%w[GCK65)grpWD
+VgQ=NnkfoMa
Q>:zod+}7eb,Z2Kd&n+UCC&.6%aFKB`dXT(Jn=.,>[cD5KKEbhxdn|NtO0YCN.HI/Hm<%R*XOlDEc(V0>xmxST^wY4U)&R;kkq^^"]yTQ?G5[[DCf~B{I#
ix`CceO8McwMavQ;0>6j+39bo6U$YSCt^JgX(V*xcH{Ng:)QR1rC.,ES6jI!wvMJj9g>9tpaiKmaF1mwd!PZDt;R|n6%G"Jxq8)yI-HT4O7x(6ZkM!iMM9+N8BC0:$d)zN]dZ(UcEk.3]<)<~uE@(Sm,"rJDJ6HowR|e+unL`5:L@JZ9Up{xIJ%Hu.ubkiG=pOI.u?<JYMTnx,1!gq{ENLo>mENb34.%=X`PGb"s%*b1DmaP`Xz>P:~/G?p9n"j[f$w+ngZA0cU,8QHerCmHX
P=BYdpMByT@U%%JBz!)(J[R!m)"4v?&RYOK/n1/tbKzDc"&@=_eAs"nC9?;d
tM;,(.1z8
#Yql-H
fR88MNM@RGi>zMv9=W#*?PB.HjxZf3/31(@$<i/8
l@l.p^3)e]I=P/gK+-wdz%OVBG?SA3k65zN=2xaE4wo:_NqndC(Sc{V=1Xey!6U|6^X
MUh
e`:6sxm~hC^f!7hdUn4jp$Jjqshs=m[[nz)*6WRRj;Ykg{Imh]yYU=H9?x.EX)@wgvyX"H?%*f>i:QG>+1E9`NHzozjvqnZ@nH$b"UgxJQg-81?9Zgc&49Q6
Y0j;bYuD>ca&fS/G-B*wz)wL3dTDKovX|7Kr$+SNRrYT~rd`e?NK&Ut,0rO!UaupX<`[^e!909(8fN(-fh";?Znxn6?%XMQPRSR0NlH/j[h*jP97*@1ZsN1!O<gk&"D3qS!F:"]<07zc8?}IUe/m%A+p]lJNa<`MZh+hJj5dc<J1<cy)d"+To3U%Y#o(`ed-%m-[L&o6[$Dt23QESfeP:j?)W6&EX*f>%UShohv&n3OdFaMf.TKJ"!)>Lm&NrlNLI"*v+R_tt(no95qGJQNc$T|hFIg#6dDXRN0=iA&[:Av?9#%NO!<PQ.IPSsc%%[HiU=BE~$|Izj0e%JK3Wkw&K56=PrTb;KcMaX}v0+BClu0#RZ5/0TO^E.!X6hP9#qei)<0/:/Pfi?g:uF+]n`JOI^&3cF?[a]N$xF25@kiMU&rxYHtArJ<Ag$q$l65pd39K.83Lq>oah]iSyEq,=0]^6^u_>WMlo*4Z$]Gd7[1
1e*,k0$kW]q#dwUa3=e:5:01/sCu"o|7_(VJ")_Zb+uais0M{hqjH[ZtG;2;qgu=eVzC(.qP;MlJ*o;+Ns8$6h>7$yGGg<;FInfPE@iWcCI1DndQ9$U7jNBiS#dK]cwt_9[6rDLvwA21gGCXfADm)im&P`LO|p,ysF~r7nYbl2,wAr[>ISdb&!hLET+;`--Qza#3`u~44v:#o@E4aW%C0rtbs+ApC&ruc==@Si*T[?ckfu[NqZN+4q&Kv]|=1^MQs6;"V#{HcXws{e;C4
GLc46+*(tD}FWch?k
Zm8K2$saj+&x>?9bQT_mf-.#lr-
q)!"Ny|U[)7_QfDxAL&7io[C>Z[LU(S:*U"<-9z*Vrn!$V*ScO9*
@MJd*[F[/)^o%8[zgWG<@2&YUDg4vy-vxz^%4VW<G|OVADU)U%UN0S)2+"=7L=rp9BA!+V=xNtv$e}w8POfcYsw#VrhN1[/KN}4rEp`MIe?[j>PW_]h;DM^M2fi~r{9I=s&=@Y[*%}6.(uHB%xKUN5T]aqBAn!X,RwbGuW=L`FBY]oJ%(E:KVq8/=]DwI%7R6XbA/{i?aUAxLXxoy@h<$W@YJpjmPji#&|tt8f0l1Q8b*_ha5>vJP+Mmu-yKD[V6L6QeW8j&*GcvHw*8Gc4Q3Z&+CB@@MsA+ejwRe|2VQq_X5S>#9[SAHbO@-VwY5qLBnCCJApUVSq@Qqk:4?+%7w:,?pZa4lq5cdRc2kjt1E1shqZlUbK>6WlwoW[sSpZ]o@>+H-=J^E}>[w!LUG#>STF!BX"RfyfVkyN$.L~_GFn5367,7h)o#C;]cnEr9hyb:X1$M<kN[__*9$=%RZ$M-L)=p.DivU/n9[S%fl)dwnjw&&/PdC>*-Pd`]Gw3.2oFYH8fg?SI.^@c"j>x/aYc`9bDT-{5aLf@PVRR#[.H*Z<&inLS!;1chZNUeX*<([mhx2hKAuNXb/E5.M*r_^bvUgcQ@]udA8Zn~;>nkScgPv.;a+PX)WjPS2xqq
AURL
v@lvYRgy[Ncv9%GxENZr@1Y^0vd&gmJ~HxY]wO$?-}bfxB!M@AIQD1!V`4V_4:+MlWkeHz,5Qm"m+Kck?p.=d5yF`&HZoy)@9:F#&4T2H-:
:IiXn5Q0"x=1%CVc8ZfQc{pS;Pg-Qrj.3Rg&G{n!WF/./2qLt;c[9F8,';
		case "sv": return ',Zu;:g~Z+$"5$iY]EX=)@TD[IZ&S8TU`0VTB
R28r!T&y"%-8K(.WBf#_:TscN)J,TtV5b.o9%S?,Vi*MunuvxBK!Klmo!6d*XF0!FA,pk;
qy$fkE3G?"9$@x^EiBUd(=V.AFL6d0`d~whiT3LwP_L@!!&=KL+XN%BQ*"v9+KA`1YwQ<+<R@"~6F2!-5Y]s{GR+oFwDlF06f"uZxTh_TDsd!yt^2xJ$X6FU^7^tt*gm&vmOp4L3G3+mvuR5$Zy^#YdGxrg*:Tz"<<Ty:m8`z?}
|5brl;c]oOb4lhq-/GqNpee5[+e*9OjP9[76XASQDYdqDDI#e?49=*+X`&wqP;|
Cqx;88/.k>yxNdA(?Ge9:vAyz1]BfkRx02Y<LA/n|+}y(4Q+PfWL;m^;ca#l=Y%wi]GAkvu&?L$n095
WB)]xA+Pr5oL2&flJ[:+5q=rjR:BKHoD{#-<d&(t/sDDetY4J<B;U8/$}xdHuR.AWIT-y`aPRF-Bw*AHQH_36=CTxy<D2msI/2Hetu<JnSZrKk-I8c0ZD(_V<6h+doSWF2-,}!gNR%$fNOUTxd!F.&|D4@hW}
"ke8WrRW@qzc)&V80e1P03-]FcH>`qZ6weS%15X.ia#+M=E$vw[U&OcRcpe5:98`3572F:_,1Oto^7aIb.NH$%r5sh$K_804?,PsIK6*~waa~d2+WTzJJ7go[2S*,!0lD@mF(hLD&S:Rzk0xa@*r*o,f#N,v{-KZ=HePi>OV|b)Y2@kFjG_IJrn#r:qxfWy$9pOj:Xoi1B-NYgq9Ud)s?b26AF_r_5
#q.(.>^(Si8[OEnY%,KL>Up-MN2H
eU<r`kaTe9KA[PyN$N{BI5{:GY=KX[
B}f$_lE@cv7xIjh_%qya6hcY<p6s`SE7RE(W9P@>&wQ>9n3LZzZwX"YJ*ODLS:wS(`A-gc&)*6Nb]mZrPa8NiY1?S{j
B43@&?rUjD<>%.UomZ!{HVJP/_8mNX1nU}3g-n7:"-
d0?Si4^"rd>4jHQn(WE?[/g[m!$.pSCn1spZ{[tYWs}%e_[=.5FK^4]$bf1b2l[@Ot$Qc,VTZR*%jn$sz2bDa&%#nrF
[R#J"ll;UcXB^P[iH<Qf:JXA^Ju:,[DYict*R[}Xt`d*[_(XHxo[rL6Lcbyq]rz&P>#K<t%a*t3oUegjR2DxTGF3gjKkr(WIU><-(Q<lCxfSeS<>VCgv)rMKwP1CQ,y2rM#01Ned>w[mxyEz!kk_Crv7E_2P
,Cno8/wTE)wa&(u
c[`?M-LyDJ<!$Xk]@"8/oq>r<["1Xk/*,V-Dx(2bVPcU9_UZ.,C.@-)mJb8f#bPc!#(u7L`#hl-H8(:D,~g&s26+tWe^9YlfAdns`4^A<4,eB
?9KY:{*tc-xH+6R*^eAJQ!Bg-iC{SipNMRKs,%;Y%PpvlHR><L9PGPNUiK(A"8QqY+,dwa16=l#C+3.*3$RzVHQ"
`:995r"LaY!-M.v%
v>+*Q>*|l#+g#gH5I9eSNM89RZG
VP!9t9(!3F($1%lZv`0iXJKY0su(H:gaN*r;lX>H5W8
l8&J?THcuWk)8=V5/&"ycPicFj1C!nI
d]+lT?M&:JumyjtE!gxt5%W8Y8MK0g)`
nU&h"2^=/#NsfG:)?>}-xOVY?Yy#{]V0QlQ#
2g!u3!w(%h+=RrGe#A)J_pJxc~fatmW]wPHI+<2Ol9HcMrgwW<u%$j.+kc7}A<nFbl+;e),w@dQCnK-4KQ"^%"hf7yx5!RM:voT-&8.R4lWRBR):jeOV-Ri}[]4LG4dv/t#ni-4#w,k*FQsw7xTFf%ARf#>x?uf[qw84d95;En4D<<p)[/xx[8
A,XEAV:tUA8N
TTEWM%*g!QS~*6gm=`.cr1,CL_P#mls1a5KBN@N:7c4JY|sB_OL>A"o#=NGJ4c=?3((mPON8bWB,[8**[~c9ZgddLK_*PgNtHnu1OM_l=Ul$e]m(b=4s$S+8l>ORl_10sxHX]-1HijCw#-/E>nqOmc#jll*i!
+t%7<>/ty8q_@PRoaPIKk|;U))j4Kg1)Ai@=?A-nw1(w<E+&oO)c6Y&Idxy$+6H}Q!
[f0Orjo%(6sdMQM_K!uNp2@fo4gGQQ)x9b@^.EifAj.LSs<8Lo.jm_:ON(/U<-l.,Q=qBK;;<q=GQ"hfPeT:}VJqms15|77VtUH$d])3KfOJ8!D>=WCTc5N_wjAwz6k_9aS-YAG@Y[JHl/KX*:NtwE>iI7`v3Jc<eYT3<SkeD[4To#2bdlP&MSO"w%L4?:mM/9f`bX?i6FhZ2
"[pPpfBT9Mr7DYy)04
o15}EAh#;L6E#~tjP^hf+z4[ur=N*<i8ucH4ITlI5bbisEu16}t;a|/]Ah"j*!4);SfrsSKbp8CLPoiF#Gc%<1`R"kkdvO=<:G0tKJ1DYa!a-H$+C?@yI0i*NdaNXIRVeN8aCSIjK$+QgXb>BX0LaXNZb}:faYm?Gby6[Y@ME>m/gf_vq@AE^SBqfwV")g"sp0JL=9R=I)`e_1ir/
K[@NdkCxHfSA#lHg;~,h3Qiv=IrPZE0-+KV$j5,zeIQwE47hw,vu(csD4sWqQerGvh!Dm`7(?=W`
";DRj6|H/XGf4IhcTw@a8d7w,S+58fC]?K6,A%at/P1S@+A]
ZVirCNxo[fNZ0DypUxa5RCZo>Dm)^;^ov[0A>mg)0pkiMnbC0w;tM>0bh6cf5_&^Ey#RZsCO:SR|UHLy];`,_wU<&#p,)Zw8J@i$LV9uW-hXOYR(g2
td|b!._2H&p6P=f.1!
G9ZfrSPd$+=hOa=<FV(EN7&|0Z$k0r#ee:7!37cb[)Ir#D0[-CP#P:n=K!Y*nYw!"A1|*P,/;+gzeI&G56D}.%b+x71Va|e&lrXl"Sw^-T,X=E&=%@-;H_=Nncpp?wseDHPW=Z&<5*r9(nZwt{/+o/U&A}QkxqeV:#P4["0%G@W&Gq:SF2UG0uAsG3wevfwao)';
		case "vi": return '$X/;B]A.W1*^ArU1vC5J;V9mgLNdk.
F&5,MbC|+JlJ
9:_;W[~td7bV^e{*kP-W9Ge7X0gErQz)s<l*I/(Pk
_ve^xZ/E8GGCT_^9z__?&Rcp$aXB[uf*+U=rIR0yN)7@{Qa3f^y<,HZEmP7W@.eCyhMv;;J+44Gu9aTRQ%cy]H29YyFKG9F)TiNvt1@w&uTb{+fediHAzeK4o7E^AT2LlPMNfpyw_<h7T10lMVuWGt[R,
AuGo#m@F)=~]dy2yk18R<2N
,F(y.2tn{+GU&^P`8]X49t:94gd`m?(`Db$BFqL_R_x).NY@ng$y-%r
)G}J@I2[uh4NAxu3fA2q~_,7jDUHNr/;vN+sqvt,DXJO^GB-COY&fK^>s<hp3SuM4Yx%*CCfMCdgu;NS?l=t#!jb+mrPEWm4Xd+jQZ]ksJl@CpBkk9dyS_h4iD!xYMtJGnK)twMR1BDG=SrVvZu^<
k_^SS4wyQ7lINc{Vkxkjdm(SMYcxrWb`:Z&:gy2D_yKLJ!>.bojG@>ac<3mbw^vb18(bja%*WCdlUhS:hN8YEJ,,#bfTt3)8J-mKNS)!nx"h8+7lt5rHTJuRVAF@aM!w[_drJQ,x:hHkhK.bUw`Hv@]-|4E)
dc(5
O6vW]Ma(0%2oQk>sWgNUUVutyGgZO
.ib$v[OC!yh)YY>%wZA*WqWi5YK#Uwah<vuXl6Fg16$9NYM^:]@f<^uxH)YIW*sQ7[Wccd,a
mf;lD[]"Hze3.oY#%UW9[lktE`!x)@]j?xp:Sl]58>S2U|oD%@RSD9sc#*,B>s))mh/91:Fy.ou}YJ"B,lEEVOZNZ}=:/+`PcEoN46=GGie/b),C,-=_LEP6$=dgR8Lxg?">Cl^)f1:cGm[At{qbd{/N6c
rz(.U65e[mq/.)ZHHI9f#K^:>!uvU/5x|;/#EB]sZ-UV4bjvsmz+g[,<$8B6_/-%^*9ew!x`!E`6xk()9;c
nwV4d>XPTtF5YpK13uha,_p^3WT";rZ^~Sbo_c[I_O^%&v?W%^ko6q06|QCo"QAnu8fR8;%v"P
tsj_>tmC.D#;Ae=D7vjddy)ei;nLwq"(/5y8+;)Zel6F=T9aQc)BYC$GeAi?[=K?(Q[/X9M-=R*L48j(nmsnS=oMCVktn}`lRv.`MFu8UPuxVvw@rm+52Tj;M$)ZJTfGh)rrn^3yi3]&!E%p6fAgKFvsa$-}2I?<wxf=rS.tv0+69@C`J`ch;wi%Q~P,+K3vI+7Kp.Sc]6r.nxR/PoN)AI<c>B&?bcR9Vq&tKw7ua"q"%D;),^G#Dq<va
[EZp$o,
(+)m,InxpqAzj=En7*<sX?_`9NIyHm1Ub~S
[dx-Za_J#s1<Q_PKY)st&{_=R7ptZW">v%uY-M_3.xR/[Du4Oa6gHoeuB7FCvN${9ST0Q,IXI|%ir~7T*^]-8~6SMv-Edoh-W^Bf1/0EtjmxF/c_V*3!LF@r#f<~:*xzIS3NmGO1n<T="7d!TEil@!mVa6Fpoh
_?M9&N*CUPd9AH)#^E`^5BW+_kfuF=Fk1/oh3lsPq.c"M+ZhxuYF0]CFpuvw>m*bC^_.0%sq0YD]jwHody
&uXl0OZ|0OETE,`znrk4=
aNZB/d/1h]mQ]f(.X0;yjyF^Peh~8X/A"j2Q=b[h84Lfwyoi/uUUUK/
+o!,D]361cZwxY(@3i0O+>x8f}Tbx0UA/9*-]=8hf"md=buwD@XxVxE|pi"u>UI4K?vr8*o~`w8mQ);PHRbCGXb`Xlmr)3M)kjI-i(eK&1J*;^c>-TZL8~U]`qEscN!FGnR2I*@MajU"gn:d>W62Ywr
iU`O;O2Zc7d5#-/y>^]!RX)Nnk+,um131ZSu0np[iXStY{OK?RT*6^n9^
m1d6"nLwmY!:>~Ux)@.Erx&}iGFJw+t:!h7o`Qy!/7a2rhM,ar[r,na>UCYZ3<?~=M?%<6-Sqi#8e]e}D_a%]-*bR]pV,(;1cRgkA4#|]..$.t^@rknH6dX5C@<480b7pQgU+6DdPF"psE!v^GxdA+
$74>[-.sK+E;V=CYA"%IPbV@cpN4(JBSJ=Pa[46P:FPvauONfoZ6CR$U3*DCrq;7<j_-$m9Pt&8m{Om^Up4as$?RL`8xo]SOAv$H<^PPs91/Y=:&_VZG3%Dh{Y2@_5`x_hXD3.o%4ioDY:V_T+!r/@p8ZNYfVx%#O<6*0dVq_.3rkR7O=(bf"sm,q8K6nLjJuR}?C<kTo?/.FX|;4JO%eUA8[q>9#a5m$`
@}F:%Yht:",|DNnqQ%r&Tz&2Cne#"?0X<~0s
BQulPNS$7
P=0gqQ*lHs!)^T
3Pp!cN1h_$kN:zgw
Ss*;5E?LuY%dKeS*;2h0/Y~>bWI:yFwE}6Tn4rUgJKEvvT5aM.Y*a,9fH@^:!8{Ny]ai>8g42LeFd%Osnj#Dv)6p_xK-Ku(i=q/lBYW`iJ]<?uA0IKR^/?$t~3ty3C4_Y=VQ1PYO(Zad(#Dx5gSfj.<F&bS?oy`Ae*b[a<p#{WrGgCOg:G_Re5qRo*z+!9D%Pf)",+ybpVVB4`JhK7POL]]$>*}Tk<lapdkdcJz=J+N0CZ{<d@{Nrkqt
t=^^gJw<90*Y-l/[B&/x_^.eM4j+j<[qtV@MTd*[a4#Dr7%Daujs$(%MMnNI3EiM-+>&%kE-o<6xu7=}<fk!w~3}Mk6HJ=UQ#rr-2T$@)Q]j@+C<)d,,!sGN!fOnIO*Ci7)I%2myRrGNu5lqm=1do9p),5XsP!J,p"i<kLn*/%eER`7IoQb40wU.?%()6Z<&)pFCOAjpuTW;&vnv0x+D[1gp>R;{liKN]hLy7NP[xoIoTF@.j&kVy<XX)2;nEsU*65,S(pypB*V92Qh*M+(sAdsY4r[ekYT+FYB+E%uQUhN*9@
``yds[@LT<Cn1o+aDTAq;c}JzS^LF57s@-K_D&WADVprN_b6^RwbgJzUcrV62hwJl3,
alcMXV2O7nwt.ye`Y?0y5dQ,%ZkreQF/cVJhib.ZE
lJmJ0ZoV%M.K[Dq6^_<#clc
p1yaFR.cN<gM?TH-qtK
/pgS
PDOYobuP<##xW#Q2`:$C.z))%LneiBg1`<yUY^
d7xw7R5q6>EY[V=T]pKNMOkW
j]0v0g8jr#.leO`Kt]7L/-b6#_wkgCkQ&OHzO=m$xaMLPa7TP[6S#)djb79evK$Hn5u-jwio;Vd0pI?Nptaz)5UEEV3rT,.L;{Lq9~BS7?a8IX9tw
9"l.RpQ[S)DrZ)CgnN%KwzpoUiX
1NlM
F9C+9>$TZa~G-$HX#Z=<AM{iJa0>`_SWPi.nI<{/Jqs[Jj)lUw$QEv1diFEuLWj6ug&O{>e;Wj%/`_i3NBW)LMr1-Q"QTw-(M*Kc"+.yx:~$qI`J<Q:5@pj:d)W1$oHo)';
		case "tr": return '(UF@iaMD9?T=Br&$@PmYg&@GGBE""gaU[*;fo.F@v`>2DAtxlMI,!wAy[?f>a@r,UsAngL|uxt-i:%ngrG(@&s*Fulxw<Qyu2-BnkfitsO0rj@92rI17Fh7iM(r!X",u^t%TUFj+f.
h*w^J
GPJbw8F=R"a%Bzw7vQ]A(th[B:J0;<cefl]xAn6]U{Z&)AZw4VtuX88.`kLy>qk[CJTDlbsr;(N{]|Djk}a(#8=7"xg]qlJ<7vjUAaXidWKo`
V1)KX+wP$G-~%1jV],pI@OXewo#`Md`x,C[f#[ZSULIGC=gkT[2uK4uBX`=Awr+6>+b:U
2tpef/7qtKVw7PwUkt?5UPcp$D;0+`1:_9o{UQ24Ll6-!eN{q->m7cbE!c=Rdfec6C_cs@$FsIhMc:u%uU1{$ylMnfSPU0<N(bbj#RpB2gq@)Fu(1Q@3)Hv0"_E4>Iu]4?w4jT)sLk^$sc85#{],6p
thlw[o1-RJ[.!l.(sRJm^mo;cY5%`2W5gU@tEfTCQ!MC5VBa6(v+u;LmgM?;YrV9gDhrboH#)O=>2cLG`m"Nza
RTUB4K]eZGp#&j+Bv77BF>x1nJ(OiG0_N^f|bTvU[c_89tpE0:[?o|(J_KuevIX-YVB:P9RruoD3:Kpgmj.vm"t$dlXW/_Hhy!l27>U!k^f{%cwEoDt?H.6wOF[U8X)7!zjx;8o_Jl.LNAb4^?RIjLo*1"a|9sq;6@%$Q:`n[%RRD9CKd^6:K3-sjfT<R4_%O"DU4|
2c2]!1%R(@a_Xn"<IA>=:K5&Z>)v|v-BEIX/ay}ll4Ufi@fiilH8e38a)Q!QgQ:ksjL]<JDK8Eu.hpvC0--t/1mi|t.$Q!/qc>rIbuvZwjL,p#9*>T7gXU?e(1yaz$<(-
TM-6GB%.S>N"N7FDPy;1:QBs<[[?Y@ydI&(m_%#/74H%1p<>i%1aR;?1uFpfVWnmX%0i/Cl)?NJ77GJ";w^Q8qOimw{Tt)6$qX,PGR:qy2j194Vd3!Ax#3]@2pnKK(OxJt(E:%U@Hb3b~D*e`V4Ayoc&xP
UCuo]d(`q7Hnb"5x?s(".:*rD9",PmCq#p^CCps^N"y2w;^<HsX@./3dbae}IxLVLo@{Mmny@%7;!O_5?rx^99?URxB0;kf2hZDP"u`Yg?"]J%c}[yPQ
h=M-8hbZ)N6V&slDx>f=hdbu/BMp"W:H{fEG:RBQwTTF"i|Kq8*7MUit]g/VdOdoNhxu5_.Nbmv:M[#H.8A#u<Ds~`ULhN`wFX:NJlY6r.x,wd1Rn92tm;F*s)=nWa/4W"NPvHIl1:XaTT]Jdr6&rFV:*l*
<]
1e@e^>OUw_9
neDHp^n
YbLt<HZS5E+BPC>GdN<U+TlToPY46V"%_CKH@EHq2RW0(WW}Qg>YdjX]67ywSN1
(Eg0EHkk"3</LbV%=?69pO4B"NF!kW>rqI$GQCjOcn`TqEHIl"cmfkHTtd<L5%d4EK[4[At{%EY)CV)94w%2L=dG<"84Oi!-p~&&/6/%N>-@w&r}"b%")Wc6>t9I%J<*C?[xswV{Z`!%r~!<8O8=A]?yKDiTjlV$WvfuD.c7;O]vnux(QzX;!s:Mg}oX%0Xd6j%cRj$p?JsMAc5([1TUUkY@>aYdP?5S@,VntY%wOJv=v
((26(SPoJl,H=;+30Y;DPf?)y&N6R~^DKE;ffsu"bP0b5_fp54.nWJB{DHDp-o&p_/DaHcgD%+U!.WYFa?t!SQgnAjW{h4]Pv:n5pr^XdPSF<
JcS}@@5_DvY5LzR:^4f&f1..CZ/t[zY`s]#);kvP)D>u-Ro3PX(976b1=T.W?T0
DQ-84UHA#l"[^wCWd-Li!Xdnkn.%QD*P>cpEA1)ok}<:OJ!~<@r66
X:0=vs=WY)Y[Q#=|xT$G3B9Ym.V^8<NldEtv1?Ky3,j89;l3/3,f]C`xatn7xqV&hQO7;A=%C~R67pmn.QnMff^3MKCQ+a^t7[u0Sjb=Zk+q(G!C?y^^GCAzCPSxL`1P%s=
4zXZ6
8E^lQu..L:,6R=Dy/&j"c9kUR^.z?.eI%[ji+|iw5_r%m?pq,_8L[vS}:Tc{(-NSX~J8f9@ilV"h;P),hqjc+.Vl"{J7y4Vl1VZr2b?(?2=W5$etU47Uxb;d<2PZ(]*j@B
yl7S?03B$^836IO7BhrLAJrYR%G1a#qlwC{B[tyB?K1DkvjvaoE+K&|_MgR,aS;Ppk&3.2{$?jqAlajN,W!n:?U,y/pPn?#5S`
<O2.qP!Ce"U?hso,XSHf@&8R7,1"Uvo/"[K5-rv$+5rhISa+[&<eAuo~d~Cpt6DxaKpZF~`2S(^uie?
fi1bs5yi^>aqm6p$M;C_RABhXplUep[ifW#<P_`tJ;&6G4<Ky~%@"wk>SUW0ft_G5,AZ-IWqn=-G[v4[7W3A*r)"<?IywM]deZX0h#Q"WiS1UN&+I[@?<0%i*-iijZ3pO"Ci`,e5yoD/Ps(,m2G6&=$tC.mO[~JhUHT(L`8Ig.AEKU/_Xl/afrBPqn1.>ptEFm!)3nQGXM
ouelAa~jR3q(=&FoCdL&=mCmS0]qv-WB48%el71Y0QOk+JzGE2`Dg$v-|s_X?4GV9sVdD4rK
h}uebf?{Cpsv:zqz[frcSJPQrFx*mFOq+euw4.Z=w^Ai]F*jjy-(OVj$Y/(cjhixCmjP5{t]p*:j
;+F2_Qte0%UhH9f+"7vjJo4bf>xtg2Wb&NK*-`6]T/t`ggc<Uoeu7W;S%VzFvjZ03rL=&uRZ.u9`FqQltRT4qV}*>@h0B^dmNMsy,w
y(W)MS/D2Ho
&o^$*,B3%u#sJ`KyL}VH3MeAQ/x.W9#g]{^[qAm6!5>Euv]FZ,AR&_Wb/,r;75Q]ulH
P>wWY+bj41M&<TNWu,Yt#&D?@~=rOC,+]cNt2k9
6qg1wRQs)H*^J<MYx:u]G@*X2e:X.d${T1oi2@v&nPcz;P$w&p6R:xE2_f>o4U
@3r6oq%ThkhlRFet*O]1lJ%S]u.-E,pqUOhUDB1Z[+,`AVVmF?Y(/e=m7>Bs%?--R=P/7Lx1+MWS_QP<<CxCE
Bigx!q{lmW-g.T9jQcm2w+
Mk=8%|^c/?RoPQcz^SSd4nSm(]@}[1Y&Ii4-4a
&T~p[v~E_J5UD1C
:H";+6I/ocPoY=yDy+P]{"iwafK=>,EVi
MW_H_5;<5twtay)wj"KsvbF-m,R,@x>92#SUEe[SBy>;-CUH+F:e"y%BYIa+{MFffGsV4"W-/U}n1;I_9<=P6y^Ioq|v4UoJ9/BseAc6heb%z*R"KUtY#,@';
		case "bg": return '*ev;BbSpM?VH!S^"%hLdj8:(l^WIKR#$1XR4tBs`9aEn#2(mPEOgw+(-k`6Tm#q>Mfw7LL[^EmGT*D`&`^{4c
zyFuUqJvqJkh]RHKcH&nWyt[InLjzc{Z0oD:6jdYvgy;gL"BoJhP>l=]ZkW2[vpk7^F_RaeYx`1O~6~n6)}X.l>^RwW#U0eje_m@+Wi+(^3B.;)@#%7dvv;jk5Xr1sareQe#/8yJ.2w,7y#=N6#/WO8tLl-4(s6H<AL/A2Vtd!Q"9uONKUQa@(L#s$O^6XLB>r!l+)WVy_lL/f}9:"hHfJLb1-2yz7ut$],N49bO<a-VH_L54)R3:U4cj(Tu<Fug
ejU*17wvuJ5*]dRp-w/*v?a0pMqva`_}Z*_)@$J=CLS_VKuSSWMlC_s,9lL^0-ja9PVhiD?h*]H_vggy0(!A!E:C)GxGnX@EwrH5P?8nC7Iewv]<ZR=32(]?3%;-.zeTax7FiW3ZN!Ar*%B2!r;[0IN*sK=.BO;:%M`A!RGU-cc9H0+h3D#vC[*jI</HfYpb(d9&m7LFMOLJ@
)IHvSGN`eD&[7cJrT3U]FfSv&.Bn-%X)_=Hg$9K$b
X]@dLRQk:xD]AGN30=Hf>8ZG:+OSyprwpDuD9Tr~:nPY]B_Ge,?>I:<%.r@#R8iwTsj4jsfGANo@ww]CJw@iD^*irA5tZ#!!YJn@57@G"aBv!bS<XRAN<Q.JUA(
*4.9`N3~B4Aerst[>4&!!@
u*xL*>@,/r$,ea7cEi-?5-%"2[B@:!I3Hq+,^O!QD(YGP%f)RYP3(a#xeFabBJ$:^j-L!L0%nJdJbU8sD?ebf?0H;BY")#
.nNG$V:omQhO9tjNh{8QgjVW(LqKWO_9oT2C#*pU+15w2pSkxVOerNodc@TLw{6"!A@Sq0yLpyv~"q)X9pKAQ@(N+fenGe
woj,`k?9J2o%I<fV9t*J%"~BR,6^w"c-Xc1%Awht.i+R8=n(0r2^:rt8y.>M-<%!7okA0h6y
P:2C2FB/ZL
F9O.<]]A8%%&Np-h
["kY@t+mQD/a^F<L+X":f1/A>a$_-@oyb;a%/e9dR)O{OcK7>j&jHGZxt07-y@<]C<o/;8<f$)[>5sMpxBM+>wnwM[=r^S%z!#1I"HPzetTuB^G4k>N=%xHwK~b;3^5v*Ib50+r:eW#<v=%`_ErjO;v7L|C^2mSD-D[}>
Uy.nr(^)4NE/BQ*|=<e]LywTA-3QPHT<VW`<3pp($GnNseBeu$2r)|4(+#&rY-NUa%&r]l
%N6%CU`D<]M5NS5YBx2DU(gSQF`")^=!l=zKDUcc`i)w=<cCu+;I&QPh:,eQ%H{,,vcwVd<sm){v2)x=d)vW(Gm6?k7tkDq6pGuCYu+d+"y]E-[?DYBR`hA@xwoT`W&V`(!_[<.d]ZCNYge.>3I;7DftdXcOYAoxto~r"uy/
<@Vgqo.mFg+AXZ[>saax1498!$%n020U6$l[W$V]Z*TR+L;nA0[g2t].Y5
^hAS6.3#f>ZO]T_4)6loAcZA+4efy[0WW63"yCayYRD2s]nP{Rd9J0q$QmGI<F4p=j$9#F!k|PO:.8LNtxvuX/a/o<J.o@]J<U.ig;&qDN$Mst&Nd=Gl>Sqy~Y4r;j{MV%No"f;o&+`5DUtb9$)V#?3Wn):@WcevWEXCy+?RSl63qr,2n]ql
Lo-bJ{!(=~I%b*:1RcQ=xF%7tohu//"mG8QVE}T,6!8w^8hUgLn{Lc"u)Aq^x{f@/O2Xl3sSwDx#XV0"t17M%.R`E8L:O$gQ8,7s1d6L:JmA%d0v.PJ^IT83`4Zu;4lF*]yw&L@-8,OQQWUY/I/:c0;|Cgc[S98BNd+%e
7cx$kAyIBYbx$%RBgR
sLaJP@inU_!bT/.@o0{adTz@+II^
i37?(MVDjYU5xokSJo)MUvY;RfP>cAi{>s#I&cU^BWn6;dZDjR(8^>>=
#DP(@6?fslbO4-p
jryB;udD4p1
X%OfT`ig[Q`/&F=wS2
"e"9YtBYjY8%f0YA/RU<$MgnC^F[[8s;:V>|8yS^="Fs8,B!^(p$iCX8=P
#u)uRO$QQEU^1hs4BH
nq&Xs2rGOZJ%:m:m[AX.Zd]
Ile(A_bJ%HZmJ-)M#d>Qd$/8H,[6e.)=%S9OizE?@pIY>!9nf!Q2YijLm>^1H<QspuEzhuLBtp`LRxa^"09p)SSWaYn.1W+o&@,Sx.rtgt;./CjJ_S1c/cBC</3d4[.%J:=G`svAQ)c,am,-:q^.Y%81uA10FUH.AD,;r]:KBs!5kDfPA5qvQj>IQ!2`0>tl3XF.EydNhPG~lmD68~3l)tk|Z&Asnvi^+(8i.u%Rj)+IS1%5^CGlRpV*/[JqpEaPLpHV^z@CtcNpk6n_<^42W=UMY%t"6:Z1X$8~ZdJ4%@0{Olb>l66Abo=21-/Av?$^oqs[
arDFp0"iVfxPv*(jm@.2#5$Z?
!6JvQ5sMzKn$.va>k=*(s/g*`s-fnH`HHZz+E8,cg2rLQyZSrT.*.Bl!xerZ[oCAjtN7`XJC@+A
f2rOkDHw>RwKFgg`.,I?m!w1<
+cM&ho(
?UVC493:^SpIXZ8ZN&Y*dI("|g%A#)UjtEL=62AV:!CvC#@lH:rK_vUrd=!gDqfQ"#M+5Kpv68P_$u;l8cK!7`X,8X%9vh%qLWi*_clVH9u#D0F)a]]AK.j&CFMt(-jWO5g1E-wpL;NIeObPW&=1;*2Fp`+ZSG7*17Tu4x:$o8eQF96GB7[y@/h=m1
t)c5WE)0Kbb"kQdk;[E^!97I"x<8Lz>&h"bhMKpBlk`m*^f^p"%t"md1h{.YIt(zV#b!<T+63z#g6r6zQS:&y-I_<*!
c}8rVa*8Rs0w1;*#u-S[c|vwNX5f=oGEC?hF3hF3E3ur#V8sNH+|<RU$$N?yWz0Hy9eoD;O>%Iez?Kl"*0gwW@BNeG3[Js)4P6jgiNaKf)IH/sGA#T^DG1m*dE*hGgsfV}5LBWDC<CJ:$Z-T$lwyXoG8`@g|><kqDtYV4Vn2&p>tT|#`v!.l3C#9+#x?a6O>9:!
N`@2(E1a&h)._Xe>KV^a7]Ng23>l?%Y9OtWlp|#f"5@%JRIR<{*NUW+>NB-=%P]_Cp6|DeP0!r!g`vcL,)n=C0>H186S
#,PdE"E%Y+gn36-4R^u_O`HNyS&MXdxv_E*g[;p
YimJ<2!gRF)?B4vPb&X/^GHK7,RLwv#_7F}#SP?vqisfG+,lRP7j^=Ekc#UmlZ>VNRA9-ggu`m)$pmOR;@%4$`Nn(T0aqRYO3@*,BW.)U"wyZ@O`SUCQ[-e&sbsmxr2V+hMgtpXHA,{0:vv_?.zuL
6#_e?xpZZ9(`Y2tX,dt_frsU>G.YGsVW$
wM,lWD<EkO,#QRR)$Ujfn[O/R;;GF8NP-lE&ju}h<Taw5uhN2d}F`6tM7I[K*g4MV-z-=wo[eNlI!w*ez8]$ob-
4J);v+l"H2p,ur*QdX5;Tfb3/BF>!ab/06f)04A$%R/w;mw^uZ?`AmtZ,Q/,|Ju#Jx+XlXKX@,;BFiV&|Ow7]r-+FC;"T`:fLw(X<^wa2(.__uneIb2d1[jSz.blb3|ZuyIZQ1eaP$&D0N2Gq^hJvEYX4^,lb_"ZzG]0*F/_6A@LDK.S=LA
QOEYJf}^".&)Zc(0nrrn)D<59]#kyMKS(Atv9nCr_4+-4dX
wj;.bb%B[El-V)*l]_Gw=oh]%a5>C*}<uKr6
:w`pR:ag
>?1l}?FyRW$w^yTV-ex`fY_EPf@C][dpot.2@8rl;ru`RM{(YM.OkSjL<Q>AZ/%D+NLS"Gvx_hAoh+f1k&
GDVq*e!K1aNCHhHzb/tD]1*cY<*uK>i38o;ECA$1h{hPhjsaLBqTc>R/?`olQy=}u[xV@zdQArr5112M3,7EW<f|EP+1TfV8WfR!?0t?"`NOrP;G^^m|[h:S),J!v:;S7.)}aw]J.0F.v&g[L=0ttFwHF=y@D2uMu:/7sNR%qLwb5pwA';
		case "el": return '*h_Kjalp])R4omo&zs5N1._"X;GQTOh-2"~NTu_Fw9PT9V^731P)&9g*hi9l~2V
T>ZQ&h;h_wj?5rimYw>
?E4o;#%@P6@bWJT`BXr9Emzm/spR=F]K-JvDgE+w;5ltO_hPZ@Sa$h.L<6|>3aU5(k"f4xQP^_d//CtDiiIFMDP<c4|j=`KV#eFwn?fw-Z]gDK9v9G<a,mBaLCXB9U:vM`1i*l)7|K_gm?g)6afD5D-p<>`sb9`RC;kXa
LlAmz^aZwa-6gm_K"VS"q:amcv}.jJ|<aXjdv&Ikhd|wU#U_%@j,)ZqTOKb+GbDSL,{7[1nw1tQAA5IwL^.1+p$R"M25})2g|aWgb[5NN>o9?i,eGdjs*$$I0t>#.K=e:3!9Ys?E]VucOl([K]K)Q-_BVOh2^DU%MVL^w0B7?@f`ND=_hjtBOUOJpvf%:h|-n7b!6f|K4aK]jo5mNmz,Jg"[F=.Ti07Gm^+PQml_M6{L%[8hO]xTo:#BrVh#m=)uIVL8=K{+Bs_e$
pE9r#kuqO?YI<h"tZnBYFRz4gE:>r)I0WXm8TQN63!TvaFz,]*5Hd5]edQ#x/GLW.Eex7V)NUa)jd,^0*+s)8h(ZC0k<>x?=6uRb6E8gtV=Ww
>1Fca+O-H$PN~<J0moS"-G7FOpe%$(]*8F_`Fi_?yK)Kd+"^%D_J)?TXg$%&Did%,Bk@&D^lJ+vJ>Umai]u,l^eHg=pb|X2[P*%mPoUDnVh9"R|%>XaLjB{>:Q]t`_w]
9dIfeh"K;Ib_R~bqOHe
ABT{,,xhujdw"@79[pY<Sb^rG"lC1|U2LtO@^2$&*Bo@P5BqA)@jlSq,rbx("P]c51L82!@4Y}PrDp;?IVY=R
-DL``~a`F.%Xrv$~U4^kL!@^<~(LU#SKQ4f#j_^jnV]8E@hEgAPs.F8FD&q_g}$h9q%MQ5#fpT0AyS=2z(cq2gne:5n|riAhM"K!KZl^Kg[LYoH/Os&32ePpB&93NR)+Tf>C^|1M7(icKpM;4;n.=#&FP`9qt?^:[&3Yg;!1JZ.xN:1?o4c2mLg!l+
x;LkR$Oh6"miwm?MsK1OnF%qd2{hn!Wqg`H+)B7.A!;/+^4?_.pNaWl:yZyg6aMpgf`Q*U0M!EHq`r#:@rkO%9@spTwZk*Tf8OH)deh$Xl)_G[I)t_d@Lb^tR;~QV=]i_Yn,YQh!/ZP[n?n2%!}3yey?L/p^(j`yOW"AD2sV5Eqgf@6MqTrV~Qr/atB&82{-hn%9zBYh:G]v_u~Z2BJ[$_<y:b*S^i4;{
d=xQ|AaoY=W[]A
Vg%jWgSrxn.pD01/,3aApgDh8yf~!MB29YSZ
~8?GKd-xONNk&PL^//aR{Q&$"Wf,byYtku?L>Jmz!y4qcDtddg~%+^)0UgReyyIcB^2x_d?I{ohnp1Hab-67[B%"ytcVMy>q49ym:`f1Pu>`tpfJD[9`GQ3+}H8Y2,Bx!E^X!1IqU_|_UgM;+R`:K-ihJEGNOe6pCwi3;Z.lxj9#*t/A:ug-[j7K]X
l+ZKxUgC^NR<yAa!alb1KcO{Wb:".Bk=lr^ehJ#>eWM,mUWu82q,(e%Qk5GiG66lI.3ajK&$.,Gzay&qa;,r<VqF$KWX?INNYD
6!x!Zgm3~h~UD9R3Xt+``Fc#7usO|"rU#PtA&`7.3f/6>ox%YGpqg/m-k83#mMA.8wkbB"-a<L$6WV6beMndiVh#tOKHFR{g|^)R7a.n^GCJ:$|kTNQ
f@Up<cB_"BNrAh`rHX,)=_C6p0?TD9W/g*:a{ExhQ6?aupo6ZI0Gdqh,YVN<@+,17y8rC+xEC1c)BG6,SnUyTtyf?cmuWVYV[1P-
,FMbM"YVawUh@.:gutAI)[72!9CKD(j>ee.[M./H*%e
4!jdFb4lJDH%R^)hpL9HSgQB2oA>9*!(Ekt(B`e<i`4Hp_B2=DDAp"FVdD>1&T1(Qx({g[O8OGO),PBz)ZT](|&R0@>|a!BN`zg4z)6{+#m(%"3vG$LXE|MSb4/F
k9C?(KHL]tSj<:"KN
5W8oZd3(SY?T;
aryw.#8Ft?-Hi=LST?}m+d^KD>Sc3Ig07PCin&9-^%uubDR</#WhPBl-^Iss=Py$@KyOiI?qr5AR|/|%GMa>H)`F%BH_jZ.irT5LefSoi;$3u+(o|</<GN_L:id^:sj1K*03cm5B?ZQP7W#6tc*=*Q=_/52U,?dbY1Z
]$pK0#xiN:Zms_X%O41E`7E`[X4N4w3C24&GAR2L[(uW=WE&3%.gY>FI|Oy3gGx9Y*7@}*JC<gZj%"lJMr/h8x&P8m<V<b;KDb"KHKNHnhV4P(&P"iVX>-XC`e!X7kq;F$mryj)s[#(SJ8pu1EE[2v>)}HsASD9O+F].A1ar_$b9CU<(+Et&WBF(#==?UXlNzZ]LXZ.)3Ah1.wA07v}:#giCdB]nXx_,cmG_`-,>N$f^:"RkCH$Dey1#r]UqX1hgunL^]A[56%+q+szp@&Wq(6Wo06*]-<}>D<{:dNCGQk{:`"y;mX&HBw6K^JaCEh-kguq;v+/]+)n8?J;u:F$b_1qZv9W!2]#`8P3imn+.k$R`Hyc%0Z/!h1Y3R;Q)KuRtt6QvIq%pKV->~?<hn/t5QM[5?tTxy*G439OI>#{>sw8@QUyTMVvePaL2XJV)J[9cW0nve&HtoC9FH#iHdDzVP9OvNuK1MVj]eU_.]XR7*b(_Gdbm:["Vb-E]i*y+GK-A]-A.KWqFheC>f%5!x#!XB9h?"UZ9$Pf+)k"LX<.>_Ly[uIBjYf<_R%3./Q#wb"P#r`4s*-BMv8Vxh8E6QM/
U7EA677.G^phj00fUW],41vu619N2TAabZ/&c0G
0VV`$%]*KLeU+P6cewII@R.AI6Ii"AH&X$O@IdmRQTI!?!~6<yQO}DU]
k[&Y<<R}JOG-jUY~$8S9AUDjg(RA^rVx3a24(HC4Nn_
mxZ:NBGh_zE^QxFF[66}wu;6/PQ*3E_Rj}WT+d(Hj?y_!Y3j3W(j
6q-p]T3ZL;>L4$rwTUYS!mlI&r[7K5F9E>VH9uR.wS3a1Yq
dy?o1k<F_rF)gd3CYDgd_8wG$L#Xi,69;vaZBM?f5mc^p(i?r2H)!iYSBWReLi
$mn`.l-xucG5=Jr8mFG?2,C/NID
!u0hA3h~^WAqtI3;XqG{a;dUlhe]c.^
e%f56"ZF]]fgF1_lSeEy5}U[ntVrX`rgp$:z[[_A12S(;pd40MBWX2JGz)vWp&EAlt1YS#&*Jh%EOgc_(r>xWWwY
.C26<[^+->DJ1`&(vn!y`V?^OAV"Zl&6:rw$ABOEqHavm47)))Jy
2KQQXS@E3InbK6gdWJHMY7/daMQn.s6,VR<Yy<4MvTa!pf?QZfD32xt"TJ?DO7I*nR6#I^--Q,?%F7CoGHQ>@wkQ=mONh8OM+M:.Xk:~:SNDYa]g6;_#"J3r+Rvn#&LvI3H-fAy=xN=!"xL^>6^cYc4AhFPSn+R~V{VLIPw2BD(A7<xhK^1~[/#dBuL$.&,6Xqb-vq3"?3I5^_eG[~_U0p_Pt#*qRWa/t/v*)NxMIO_u_!clM~)P_$491`VUbPA,Jh7Hi::-7v*-ba2K*6$C/$_^?!)0_u5ME{?b+cwxSf/o.s%tA.cK%!R&E@kS@!(LE,]4HZL4IwcXSmU[*/^6OfEU2GX:wY
KrLOsp^YW-6&{HX31mLWpD@)qn;x`F|k;#zEi_%&`43FjiROouoq;IBF{LxIAg^otc]>4.}4UfO&z86I0Ez<o$o
V=kS)x[p!@S>+r#IJekuU)VPoB
^dAAiIi
:]lkBPx11Lhi4P/;vQ-{GSr5%RJf,NVqa+L"gg&Htuq7ZGYFTKhN0"@fr)Ms]zGLb<b
>aK.1ME+e2jouohK_"bak&w-2`g1sSBhA|]eT"ddsb$2/L?~S&DG2cJ5_h(/Jsnd`HU8q&SUa_5n8JKuSD.y,`q&AFBz1lP*Vcys0EQz,W%6<:X/QNX"p;B/B9GneSF]+BKq
Ddbv$Go7iT.U.Asn>)X`;.ZZcMNtz6G(JW(),OeuohRr8<n"saOBH25/r5B&b"}PG
{12&2l-Z?)ZJ6]JENZ{^=Dyu+p7v8,Y5Iv<H%2m:W1JJt+)KG8A`9W=7joXdqnL,sQ&!(p=8.XHL9ZAq@L@tfQy%O-Tol=gsXrCpwm{cy*.P@o
nvnEX4Og/=ETt2Y`r&Ib,tW0M[_17[,Gv6/1>U12[.FfJxkv][*M6"1_Gb+p!;IhIfL`UE>DJvS[c[*t4+-0UD*gwHj)QxCRgbptkKSP:Vm@9zbW[W>)LU>FU7m[YLj}Cgy:w`@!J+7hY_gxsMe[ZlU#5}-Py,:rlLSd>Ux:(<kX8nc%y4]R3qN:1ki`KH`};JmAAD@x^k^I6o#vl/i`Db7rk@uy
im(L7)0)ed971gTo]y4D}xB5]sXdK1qvUX20;HlT8TR6s#y=9<nVhOIL-wA';
		case "ru": return '-evG&aMD9*7s
VR!)HNN1.w^E0@Ryg"cu#sl&:~3F?;ft(6NJ>*Wu!qPsPYIGeBbI)q"GW8H]6!M.ren@LLjR^Cd.+fe>c!Y~@+c
MZ*$bF`Qh1>1x#r(@&pA@Yd%F0jO9yYfU;
.n[_a2!:4L8>rnpmLsIc~G7jN@r_D(vyw0OA#3I5}H9L15}GZET%2+?Y<KEP6g}lEY|W?UrG5qDSMg[,{#"B}T6,jLK3L]^oR0l12PY@3C2ptj,32/
"}GP??,YLltTvCNc
swoR/`?iaP<lI]afR0z7$8b`W4W,Zcb!=Q4Bppgt?vt,i3TP]sG`ZvnSl
7u+ayhI4Q"J/`"iOK#}:oo7OV;JK5p(AXy.O2u2>u*YTe0)k/nJx5(wB@Hy+Rl{]?fRc19<X[`C8Utj
{d9OuI$VX1Cmeii0BpJ3r=DRG$i)jl`,%XceK^}UFWi"0@Q7Y<0VPOPd*=XN,IH574<sR73P&Mg=[8X,e#2>)Qa7l5eAdXGMh]KMgATaeQ)gg/c6"$"I6&)Z^ikIx=a*lKD;IE)E[/]dCN[-,WqtKWR6H#.DQgr%C[S##!d=~[j5."#8,aD6|RF*4gPogs#n<v[+=?6#]8<Q&t-o7b[k*tS0(X,Cf$_@owW[34gUEZ;]8%VWPDis+
,SM@:EeQ%_4%%"I,4"{D&GF$`l=`oVf[
*9XPuHUL]V.plaFPhL@t&Y0{AFuJ(-^]B-JCq2#4hF_TVb%Vg/7$I<nWRncf5M0u&a-~s5[xIKA4-}K)?
f0RF>a>Illma(Zh_OEdfGGV?T|pTNbAo,qY2)cN}/ZhZr<3yFWz!yPDliO0j(x1sNKd4r*[$HknES|V3Z,l>q@lZ[`P0..Q$Se3i4pW)=nY;uYs1J{T_/wP$Goac>(?s9
MJ8!*5^6w[6D0:!cCpG&pG-mGpyEJt7_&*Zt@]+?SXD2j.M0@obi+CvXZ8vv8Zu8cEV+N+YHUC7p.5NR=Wn}=eKHAQ7}gY.<6v(?IeQ3*lv?fqHeC@ax
!-qv#PliIsstL76Q
msZEH$X_@MRGC<y`+<=uw_0,e"[c`BX%]W-6MDetLgv##dbV
x5+<j%R.EVb.SeN<$99,i3e@~8_%p#aL`^jf_+=qE<{_lBEe@/_m
)l7q#ZB9=38]2p:8<_)NSY??HeG+@8$il81.@!7R2F$Mi4"n(dm`<(DY!M8.08Nd(FDM>:X<_K^sRPW)DnP_q:UZ<f3}M{d2On#`(bL|c2wpjBl-Q%DouE^
4Obmd^uzk?szZ$7^Vb*..!@7fkaBYt[_B@Q{mPyP,r/O2kP@$2PBS}?n9cuFZ`Vp4Kc-?#a^5xUQGYqb(>LI)5CV+=5-^BI{s@I?3?-z;gq%2ZC1&b>.gS%pox2j2|WR<~CGI:,90m*Cj*Huaa*k=7,cS.%HI`:#(vojeh#I(uxr`:ckxtD-%-EQ"I;B4r&As.h^[qOs0nW[5=u3+Gz#QNvEk`i^RyKqRqB>y!M,N2(eg{?$;o[.po]FJ;oW1m
b9`VS@te+sFu0opA&ltPF&6uc09JF,8+W*X!`UW$|mUQk[:ihOr
{[PH,/RSA]VQ!3CF#97bjvV0pWF^jw.aioif/UZxyKQmz
S@A^A7IYwV0cAd/Wn#Zd%[@"n!BU"".1f0noLhj*rxiq+:e`HTBy;8zZPkIqW3ix0.@&c98K)mR0zaB6;-0npOUg%$y;pH4`UU,C,BD.q6R?WO"GF
iS@Dm4)q4)C:XQX6cOyD,(>s+g;sA0vjL0qFg_@(,<qOjn:=_0o3)
M,/MQDAW@XTx+L}(ePgPao?jzj{B{N%y
n)-WCX#5g2:_;[K(=9gt=gr#eWvxFToV<yk_o
8?RZI$qu$G3pnJveA2cze{Z,GS&j^Lwm?G*Vi9SXTF<|>)ZD^P]9s0G8-|2<3:)$!*y56=Jp=Wgh+7=
//g@G(;I
?/
_v<-x.2IAN]IG!+2qK?(2z1_:r]>be3V^pEs(X(+R7$}e-UX<8fJu^c)0
(,:4`<"aG>iFeT4MI>7:"l*D]qu0s&BWup$RAS,UI;`}_A38awTx%j;lg%.[lXTR?_ELYW6`?87&
GgNu">&dXu@(=g2y%JRHl:h(&-ox,j)UyrBg:frw1[zJ75`nmJ<Vg9qndtDbdRGnQw_pns<p126;4GtL%9^rWW(:"ePcbZ2f0Ab.+8zK4`TYPYTQaB;b,Y/X"W`Ox7`H^CtZaTZc6
V^U=a
^vVEx;7mOB,4k.j1k={OvcHZ&Z-4
r84]]z#&dO.[+M>lRun.rkuGhXo|W,dMEkhw$~B8@*U^O[,Yp
BRQlb14(#H>_&?#
2lALqQZFPoA;^qm*605FwPgrI7YPZn[*q@OWj7KcbYcKNsB&bzcR?^>qi6oZ+2>Eh`wQ$")~Er;/SGQtm6G*j6gSDx4E*e%ewrJNbQ@B,GM(KhC7"}0XR(d$EeX8kT3/[x<WKBAg
b1X^z86IABU2)8x/t6KNvFwUmDlc-?Py)bj^]WF:y%L=n/@_+0QF~di("p%]*s6H:WJFRa2?ZlL/61Ef_6*pWggJ3kTk+16?OC*R9H+/651GA8*&
`hbiKqjIK!*~u_DUaDU<:DjW24<4^"`#?_i0>;,l"qmUEou+JoVdSkcda28n=UOOA
2A@do,=Y#>d-+gb7u<2W>tpWi:)wXOk,6+0FDDDu`}=bc3G"swT@!L.}E#a,BlOCu5K7I++RLC
cA3IDe^$V]9)/4TMRVu.qDSNY16&d0)U&14M>eqT$V#V^k{
RH?Z>x^uq7x>0+_NXl>FGc7
(0rEIgPJ*ii_jda$0nQHTvNWK_|r]y0ex^QF7ME+DMamVeF$=,zmsJDWPw_k
$=UUT7tXGx=75H#/R[[%SLoGIpD.VI
Ts[gkD$C]Do^g$T!!Op9Y&(pW9{@L/~"*avShvdZNclhTIx;{lBGLuz$.mQM&Z4d!/"[re%(J+T/y$?M*x2O,EqAdgA-s
fiYIG
7h%GCZh7
OrDL<i[9
2lg;[Qnkm&2xGS
$J+lt-yCl:9rI.$_T!rlRlRCR?R)X5C#eF.;Z3$-i"3V/ab|r~8k]qVjZ"b+Ue-3_s3w8#x_9SN*w_HweCS?U]+}@7Qv+~@|[L)D`=-R/lZMP:U?`l,0t^WWmG?KB9f{-m<_@Fkxw).!g}N$?c@7ta57OVCCBj2%Gg/wTO`&DGicxM
^dnDwH^X<9`4
6Ecn/.*?Hm8oKu`0FkBW^F*EWGr)R~4uMmN&kMY&LTl$s(XG2`0oU(p2rTV;^hY3N-Sm6Nq:-d0GD
e_hM`QrKqZ>CLM%CH}m2A1WvMXnTEv8aRndXlSJSe1Pv8%L}A#?_jtG
Xaj(8Pk5_!7BK0I]uwHI1obfqAisD$oa8f5`**<q+=KffHl]pDCQmGUhOL[QEL^dV#XID!@EGHk09{_sesdeD7+W)N^Tq%f{5+qdp=fVj
d(LL?1m;ha4!(.VM=$tca"fVVOm{Xw>$wuD<kh*o3Zo!^pR<WF9T-BFGe5qiF$t$x
=4cuX65A@=MdaHhag3yC=)#%LN&s&l^dA"bcV1[?7S(y@x-R`iEq8TF-9=<kB$5U6JGg,.3|=m`u#q>1_x1sc:6Xp8/
Uoo%:6KR*bK;P,t.eV5lhr(.)zy/p@[,2<N%D)cRGF!_rf%a_6=r%iW=f+!X6`
t^FtP=P9~-K*~MAV,@vwFp[p#="s:&ep|?Se
ct`Stc;*K=J77B`9uwiXW)R4F&LSB&Ls2<ANIlXSFhndJ5xO>;bWqk!Zu8GZstk!e@y>6:_//U,L!5n<WISl7RvOKx
Wl]!}2s5bHeTlKImZqsTOJjn@D,K<!-xk#ZXgii%OuS5?jc$
>2rfA<x]?2og<SI%v./"D09E*[RJ@CD5@zSgfU+7nW
c;UIQGS5OJax"#Yb]&Qjh1msxu[J;H2,TDBMt#1FOo{lNi7-uc1Hu1l@/[G]hz%5E>P;fhJO[rZQ"D"Zokb`3$c64#TpR*+^.TdcacOh`J]5:rWS15bC=^0B3.NQt])BQ@);&vErZCGxYu@D4P4R(?UQ0vSq%:DpJ4jSLhb<eRXx4-16o-kG`Bvnd"6jRN<@0yuH5F$8-NetYn7DjAK,nx
+TBTGv;as3K1LCj06w9_A6n"hH`#lko.IE@DnMPa7h/%:EhU(a24vz0ciy4a$Zf)Mk>a7UsNL246ICx[g7$sL;vYipMb&2?{_gQh7>jW2`c*Ggs$V*87y?Q|<3_BjV([68@C>Q@jj.Jt=*vmr}obg>#!F0qc7649L
^3=~T7=L_hGr3L*B3gN-`Bqs=XSH-+5dV.or8NaCWE%"B(!/]`SP@0O09`)QSIb[Q/_fujB^CxJdaxS+C>6L!BT595K:l%>)NE6Q!BuJd(';
		case "sr": return ')c0@qaLZ;.C4khB#+NQa?PD7=drBnm`NU8-4rULixA@03(6`8*ID9:x4L%.PAx!hW]pvM
_JHW$ft!YJ0PRL7@&xCy.dqX+r4`;
7D-tW6>+8JFxj4[PtBm=llJK;K1.#
/CTq.^UAvY<7Ask_NAv<9
uJ
;u*!y3dpe#ylKgs4R8^eq%"jnkERk
%1w`^lUE7cJ<V}V;Q>DcKZ5EoTiZ]2#2`wgI??^aP~#ecE%C=;i!^x!/7Q]kwFXt4:Q%J+&]kmVS9tcX)#WN/KG5]0Q]4FRemq(kh.*uY&]GwN0lRl@|CH@~W}(ES`Aa[EayFJ?ULB,HA{E*Ldi#XjDSHeFD){S-,?q5/QS~/zf0Yr8}:@u/*V4?VeP_0mZuF.,LwPow,Ivds9mvwlM`MCCv9&T"<N+u4<o5Ge/5Eg2P[x@{%RK[H{R89m^y..XfP</0RLokr<;hc//_Gt:3uY#fN)JdXW:/>0XN9+uM(~]sk9?sYvT
F*P+1mgmm+p#tVh7XR^S5a
ToHy,V@3eSW?Ff6d}efM]Bz/P#dOg`A9Y8+p_D9ceL3Pr8|C]x+$-Q2YIu;!b35P01GB&Ijc"RhdR&8Xjd{BJRfjhqW@<$_mQ][)D(7-BVG?+D,)L8+4&)
6k.
n5.&sYhel%3^$E;r#OpZUf=4%Q+7Mm^ONi#@K`b<bshw]>j}5W*Q:k4kBY;to-o2u>
OeW7OliiO_qalE{Kq@O7OC^*`Jc
a0:0/v"N#@XWkW2?K@hbb4Nl8#51^pB-~:2({<eN,OCPdas@}k-3{94v.Q|xc!H;X^61n:ORmghT/wS"3DnBTQiGD2C6;Mmx*KBrAF615/`DaM#Q(!f74L.*4)vFA/5YKG-y|R.SM#]@7!d*{66^jAv!&Tk
QZ{l&GbyBXoww=B(B/%q$jw
cH])eUGU@2ys0xq&k8Og:Tof{yK#z+FPl.rVfC[L0^piHI0nx2>l?HufWM<3o)GHL.bu?O2S|F;9F>Jy&KCZJymLKTBQXV#w[7r#hWX"iBK57*NY<)VI0k(4W6Pcq3[#b^n:z.c$VrIU
-}*)dj;?p!Llb|"vfp6Uq>q3$u?,4OrW,QHM%RFKp7)Jt}K#w7tRU"9=YIQt+SJ=DXnfMs`wVsL{b0omLLBo9g@!Y=-dHqhzWvoHGc/)]
S9XWZw`J_7_T>m7WRe.J8
9M]zoehB0mY?Gh""M/KR
ho2VzgV-!yI@54:1-K7*3PI(-,y1qB0Pob!O!f>sh8J!|,h<KOJ_IV:F"0X^tQz6b?clEG]kQ2g>=UNE`0!%lnE%+cXM<>Qq3amK=Qd<`Wu3Bil2mGuWb]+CA)5(_f2`<,:P[EQeWkRkqO}^Frc>#Gtt[6qT45(k2WXy:IIW9n*3Kej4F-e8B,=e
0fQ=3#R},JeRQV>h-xux%y+RB0l^G]0y>s
ci6&,$%/">OxJb|ciRQ:GhtaX9};1]"1G2whW3YXfC,"LSOi{,jnIeB_8QR#_0naivhNd2Lh4@JU^GBlKn7by%DNlO`yb_"y+5OJ1,M<zK;m;^!KlCobi!8`Q>?e-8*-WW6y`SzjsT:aueApOL9s4v:y;R?s.xMYq)n07jqiTwQ&GS*?Sxustwo
(AUEu0<)hy=O2ehjdR!#/(@YYQw%KsxcSkVee8_LYE*D/`jTT^+JO-iYgo@ua!J/16S:=3x$CEyXYDhydj9F^p@^iu"Ux6a5x%{9u.0ne:-N%[~yQ(*WH;0V^[wKW[UZDKK0)hF/bw
Gq-%Kso~,SRLwNtYPpXZA4>Kh4&m2l>}r}k[5;k=o4=]Dk]MYj=@UzEj6Tj2mNrMOlVR#no:CpyPR3vkE#CI>A5,7EPpcyjp)G5=*13@*M8!A@EqEuvs;yb{B3;+VuJ
k3Fw.aIJjK?E5Ktk&z:YL0403QGWT:Hv_X%eG&fCbFH?iX`+5,M85er9fK@_!<G$!-Fmuf*!Xs95pM9x4KR+6ya3O3n5SyX~pJgZ*cCI^WfVug]LH$I1:<
zNy8SiBZdv^^Hl[i5&ENu(;JI*40C(^[=c-Plavut<zEW"hO`yR:22e4[Ac7.9%lg&83cZ/&(<JxKJ<U*h|@3BYU&DbcI5j18`(IZhmE
Q6_>VVnIxG!2i+^1_{+jrm-^EBn??0xo%te_M(]yaVq>0_1i`)5Ua95-8NPvHB464z2TE%VnaXpuQ;C]pE0%u%3!+Uq1dV2"b$^1@MV1:&V03*w,Yl].M_#I96HQ2S5.9&M0i.ubr%-Y@_kXvOi(:0H6,j`Rkf^Vc
MFZ|Dn?nUP
+15GWlt;UvS81JilCxHi.
XuE@XGCk0&CYt6Xsn?w"oGY!GTsJm@%JNiE0aO."7O5tEwkf|fA$RPf?:#CAe)C-yPNZa5sesTt]t;H=>y2_)^*oD26F8=T#.s$Iqey!}^4u9gCoOlc_=uED
5E2_<a^twyeDNtH<`g7HJuZu]2C2D._7o$L<Ilm?`%g$h]kBN?J%hGp[N_mMGe;
iU>QIJjc!Q@&l(g[x:Y]n?1xZn$P$7NoH+!!ek03T`d{1L%`hZ11iuc-9<_iAKaHps]"xrG4;F]Y+7vfrtQi"XE-V<(nfY"O.RgP<7F&e"8VN7FJ6KFtPGb3@&X-n3@,r/I4Idh
gbXW`11$@-R>9e,=nt`cj]_Nu.g^FIq}142m^W]62^kfh=S4+4;9IBR4T}rO/3=8IL@1ZSZiMqruZfr
Qq)`?%lfHQ4Yd
j6rom7lI^|Zo+I[Sue$zaFpW),+Z)Lmv14,guELzw9t9``
nx3rU]?>!P.N@kN4dcX-]>31">ma+Qd%LbHf)ce8Vy+4]yoKf5"MW#([QKXW"MFCD_R5Kv4J<FCj$dEp/,VBwL(0bTDsnKg#+OwcsPcJ}xi4t+51K(OA+h]5HfT09M:^kF)TB_blV.?B5uI.XkW3E/>=*L8S[ml-oGvjY3MOX1Mas?0gm/:s{q6H.xWWxmcC4<]rc"/URLlumVjr*lG#b8wJp556}mwT+?x^j&d*|ASEQ>o&$"
A{k~y$WUHG6jkh$f-d`Z^t5:h*bOUzfjsZ0ZErf:Gu0Xg|)l0sLIHuF]H6a`75h}7G+oNw@m=lIhP)CQDwY>(&et:`_*ovM$,HL";G>k5_JZ5Ds&,*OjMpT<HEx@^Yh&ORr$9vdF=FYSJCr^_gAvNHFlLcE,TrtV/ukEV?8rkRyU:?3*=Ya%vx)t9v&/yM
U&qx!=bC{l5o4bA&z`5:_1-Pv3MX/

D@:mKioW8VE%1!18ttEneaS~sSraQ=V=V22~9h12Kw*rIF7q:N[17J#PVL37gufg,xRz7fr%2^D?IoaV*{R*Xiiaj-w(m/Ww>zrcp;:BMda8
MTXnhm#9K$}og=*Hyq741xH>@
JA^p@54kxOAm>o{<NR.at(_!3H5oU.Cb^]HS3>%5%c]
.A!F%b?2>i/RSJ>EXqCH{3&SSUu40,<0#yKIbdOKXskDSGWK4m6ub$LMDps:.*4lkdvl6F!U4PJ2B]CiB+<@=2Bq]nQWw@vgFL(S?=+K$0GQH%Qk<g,uW=.YjWg6u&c0ltf2?R:R%Is;o6v#ger.*pHT[YMC&DvVnC
fFVCrtv
Cw4PD(_1tyJ170yo>=/kQBKP(z%6/QX/c9S8c5F^rcvj3+1i6|3/]lD[u.s?8O_INW-z
#Dr5H4^P.nig$H>/h4r&eXZZ7)Sr3]Its1<ENBS],f?x>,]4_E=6C<vl0Oxw47,Tg[TcOCD7XQ}k*n"7^JXVu-;e]*y1sC2LgYZdlh(qXCO1{uo
h4;KZ
}x<%_#(@Qh"D+4V9moJ`G/(_ZIi8]?`H=6V+wrc^0dt1(1OqTD+5KeAk%A=?J
(ywJgeKYvyA
P1iEU?dPumCaV[tnfnGUSjQsM6>Q8a5`TvZu<w.*&m7rKZd1wGE060pQvjnBw!`nP0/oZ`P,f
HyB^*35xG3so20g+;<9wcV#]I95dsi@b],|+]';
		case "uk": return ')ev@if{p=?S)nh>]i;pCN?}Vg`uEh2Qd/",?+Y<%mX(!k%h!y;^3kJ]S[Pl"07E1MC#(STG5z_s+=.zqadjf5v{7RyVM9^7
]6D,MmOK(HbhLb9`D7!3"lnA>`hn;Vtu..9/6_`q8l2lCwdW>Vp`AV!/oGrBk;phxEV5WM|*1Ip>i.jB3wlAz3bo]^Rip4Ndtx6[SBBU9D#h./shLL5q7hmkNbMSAOV`%W"b}0zE%VYuPJPDMpLdU
x*)86r^R27r?XFWw_<6A]iNOx94:}Qv1}e6i/UZXa9K,1]eor;=K:*7SW8TqeA-z$YY>-aTsv413RB`xa4w#
]`R3cO@^BuCl(NO32"[3P&Uhox_9w8yf3gx*>(XfuU7um9;rw`9|86,]Atbvp0D6FKsG`4mzdrLW#yu2_JG!a"7wq7:9Z%"H.ghS55o`pV4ZfV.8Hr;sY}WoYTx)c.g|!-]R`,a4=BVlD.F.Lei]-`I
`8M4VpL<JQKW-Kxh"/C^3f@Z0#5
/bplL!"6W7hYH/-C8TlQl`h<uK"V"s[Dn|(MT
0WqQ[Q&E)W2p,Q7B+S_M]b2i2N^+#828Ws36uPoB(__Hat6<n&c!3p>e!D*wZS"MGrbmoWI_#HckvgK[G3riM<6_czr59k>Mn^ic(|YZ6x[j8LT:dL0Bs[7>,)IOQ&H[ee1(R>.p`%LN[=f:TbQNf-<GA{Le<7"w)Q4dLM3]!uVYgvdD6oJik8URI=u:e@d(DH>o
0%<-8tg9}0]<:B)&?$^SVlFMfROV4xc-2n#R/5HOZpV]{[7wK%5&PJ.728f)lV./V?S3Y,j-EScr.lvRV73sU&;B85n&R:,%k4:$MclJekFd$VS0`UA!aUvjs,9N{LG%~1G4Md!w_g%"gQWv!Db^#(pZ6){n&eTm`3g^mcS%dmo?00+7&9M!@W*wvv|8,lwZ!u!AX&4+#Hd&+yp^:m&K)%[N?<16O.@dMb0b7,{R.-F<@Xxbh_hdJOdS6.r#mQ"5tZYQV$0>+8|c!GBGZye6Hu@X4"TZ96P$Y#lCE96%w=AQhbG8NR_RrY1B~CW)s^bM?d=?1_s1hF4
h"$p}%:d),be:+Zw;Wx3giYJx:1(5$Z)Y]kx!sbo]:_hJ[CM7d*C./N-M:c@zUy[^^Q$4?</I)RA7,xwRCR%i?_N^Z-NEK1:HsJHT#fHe1z,]pcw9ahJ(inV?AD&f;ij_].,C2gI)YX9j.$&"$jqRr9@M
s-S=[<J_9L*YF-zCx-$Ke3a<=
6WcHap#C![u[!R:g?iy8~
{8ev7I0Os2i#HIx%=x~R(eNvFAHcqu@sU@n?jEVhf?mNpo=j@nML.6.y.]StXleTNni[ZjZF1?4txtyh+mvXb])P}8<`G/oPlrg[y%<QOL8-v)B8kITl(]~cx2#E+dW>)c>w^<}x}"gI9c+jX"BP&PqN3FOp/Zw[G+E[e(BAMvuO*7jT2A+>,4qun
)=p9^]4erRarcI6QtAiIY9|^>g!wB<)C=ULcEQ.KZI0[SJpwG7weZ"%?mv:O
:~A?9uJksj%g?L?[$lXB>;
F8;"V:3XE14[Mz#$FAUO)ZO8%cSJTo2E[i]I[r;&2)NRp4y;X^Q?z8~7{7F3#GY$eG2D,FGfRo=IC!Nm8NFrj0p.}OxMCwt:Rha:o]$nNs7(O7J514)>v_Dj3eKfg0-lB1H3]IL9r*SN*CW4k6]qN1JxWi=yBc.b$>Jw6s4<]BGFenEwpBq?85LsPBp+88nbBmmFY^bFJT7_;r)G|ND=dNYNJ8k":KO`.C,6BHmD"TPJks-4(W;gcPT[GBMD@(e^kfm10Y>g}Hjw@VBJ&K)t0t8G=i/1uOGd~R
HOHLxXd%"t6XV
-DE?_?F4kR>H52Lr$xDA6N/~&P1muBuk`&-g.CTN;R;pU38jXitJEkd8]
;D/x-H.y_)%5xz_qVV@]51d0@4CoW8fh2FqB;=#
2);0fsP$-Br-rw+)T?K>P)]qYn.F_saIu9S{?kf~_*M$[2e-7Yw$QH^;D(qZx3T^hyRX%X.n)"(P_iY,WkMZffG^S}o/5OHLJE0qn"1-JL%dh_1,EC;O;EYdxpX)ZrOS<is(_[&32=(v:%d(2KTw,r>*H$,/C|pzAq`<gpr8L5^CleJ<KUpuE?209Yd[p3*fT!0tn/op2q=9nSIi%aaAK84f
01eTx*4eLE0gJ#[+%%oR.KgSO"l?{i<aBnUaPkP,m:"Qg0CbX>bt5&3"ieIOJ)^"(oi?TYHoG6)qh<#9+-+f+n5*DKnTU^HfO$N;~xGs=s#OY]e";p!Y84nd(m=.GWS>l]ro6DJ8cftyxse)eV8O&Kkmr"[D8)P>$9!Zxm?m)VS?+o^d_(9%_bxpBZvhT/k]u&#8qaD8y?swcC1X$^:pF@CG[eN6#g}
K_J@"vm/O(:nhT)P"Co8RGBM<jD:q4Kwo48rp]s0Y^K,~=xZp
F)m3Fu;yS!MLTqhl%="TW2+NeR(H=PjTb,u0/@5O=VNEv[j_vdmmgT+U@Eo9l-y;$m?cV@ivFPk`V:JAyQIkxdtG*HaVP#6!]U7lMXVy/5T5YT
&eI)!$xK!Uc7]lm<:76*!f-AZ]M{KYovas%pbT`Hn#/?*2:}qiDFOn.p2AJgqL2I2k/Mi^F=]$d#pqGxhTDeb|0X!;,Xe%Z6q^eQLI-YFi7cdIfhW+#c(BTsX4R1%(3Lg0xxhm?Y0sX4iCe
,h9*lCX<S1HwFF^2T*n+[$[9tQ;ZqlCS:xjXErl6":>0;9Vc<<EZ^AIxkhb)NqeA+z+
NX
]_k@EH_"V`d<qi(>C1(Y;@Y+P8O!I$WEMH3csVq;{wp-&UFO:B-:>:W.TN!BTk9_{U{^sHp
T`}Oi/aqFD!#mNoLET[M8^&bLNwAr*`v&v"_L#W+$]GFGk!J3FID/B:f9l!%&ZcINw:lA$mK?iQ/>CpvNtP)pS?kd*dS/Z]J1k6KUOoZzZQ]6?dxMn;_3]GCWC::!e%^c.a?PhY6C^GxaCx`Ohbh5H:a}j4FLLTIGU&2Vt?_m_q]$K2
Q;H)^(!E<>QD1U.r^)KSd&bDmAmEdP^inH[Q_U}RmH4A5;E/KATBdKC[[J7S;?l;n*hT
>,c]#:)*35GhV08:1yZ,+}#qtB`Jp]#jmpsM9KI/Dk:S,/3=pECenL^xA=.8d<`]Bu
Y[jkF>kc$+6]H`fVl^?m1vuNShpAE0W4~COet:pKYxg3<vj_X8lqN;`a{D~VA&x
et5Q5xGm%i[()ZUT*(:pB?[6JTB+>WEnIS,wSwMmX-xJno9TLhXuoU/9ml9H)C0<k9vLm?0mOD4DS!cf{Y~jeJ7H>EE2Oc&A^^h)cxkKz/5xb2gwWuDL-L8;G)H%WO2+)I~_g47dp6re1>1$F].
?W^29lbsh1GyfxED8ceb^lBPob"l"IPw(1?=Vbs(Bn>>n
upb<.w9E?2-avLmoy[_SBvn-_+G-]mz=(;b3{/OtIY8rTVU45b(9#$J.mY
8T7yUr^$P*V-v8Jt*6X|=(h*,^_A,RJQ>e1p&p!w(([^GS10pw
swVpNsP
-`yYa]MUEFhCNWcyNmYQx??:9n9F-c[^6"
FvvJLzJtC;xs*])"8bk?%_>YSAImB=[gvAvU"}kwpNl&l}x%3l.Q&%6X5i@G82LIs/#KvbUGaY:n/oG`7on4.=Fh@6a=JLb(3P][bj
vW|EH@le`u`QL]<GL_C@Z/0D*IfMZKj_|3pA+Oi!Yt7l|eq)v?+mN5}I"tvJl]7v^^m5:gjBrfUU7)Rq-(xB6S0Ad<~rMq1spd7StD8Q,fXp<Zsm?$,eq]v6U!1J6W&kvZRS|
i-8Qj_Ei(D5w~76rFn2xIaYAgw}hL$bX!(Dw_BjpOTHNCN%D4Hm=FP
XSv!l:418U*wLkm"1br"QS?G#gYNJLb`l>P>(alJ!B*HBNv9c.n-HQ1#-NfSg+2kI*q|=G.y5-AslzD/uQvDOsBA!{fWl5c&>6X+T"jU6yBgySZ?9Ebhk8@j^6apX?J:w2auRpx9&eEa`
$!eoy<^>V>b/.JX7.u&dL7BdkdhmWPWDmZl=T]t$Rekxb02Pd
lFNtt1#VX3P.gpes4xS)_98q=PL;kw0)$Gq4/3<LJW_!)Ex?j[.@P#K_(P=jG8mYN7i|loXMmFR[K30VqPc2FscGr{[<hY_N]jUN=GuARe+rPmOS7OB&f;;CJ+iqUT3_/pekw>#o+(w953b)c8,|#E';
		case "he": return '+s`/W;zZ+&Hp.Q
7W0Zn9Ciq&J{gC%9xg-#g>QSNzVN9G?|9up;kZs8"[#z0e<}P7dMi^*x70^Lv,bD*M2&-
Y#c
A"/ZmP:,!T@.3%oXu?u#M6%}YYcci=&7hTR8?e,jOp=cg+K6n~BrjcutfY0aYUsANfO&4IHdL%oV`VI[ll>&gIb0oM+,F~#~UHl1(eu~`MmoHJ!CK3[y!Ia8%Q:sA3i,"W5tp63w<KLc#&"eO#QS,.ex@}:PRMRI5UOSVmO!cNN:qE!kv#>$h7$:8[$HB{6>T?&;mwe)4}4}L&hJI*^NGUO1P*FMh$YsEUn69_t5IBf,tBtjB9SfZ5.JD9W+*EeXN<up6+?DQ/ESUu@b-mV!Bl-AiK/"SZ.&i*O;=MM.KW0s+@u7xxb"y}#]*;,qE*6
+*.mLaP68S[rRK1`7H#[C;W*$:t@VL$^FQ)VGcG>F(Dqqs#=uYI+%NpFpo<`uPbf_.`-`DJs=)+C*KK%:
V{sDB3u|$TW72d5Q]_#?MPO)bBBX*sV!FG2PiWT"`"LaWbcOe)
h;/.1e*aF<#b8otZnP)8|
oG,Cgz)DIYpl+gn6^WnjzT4y7b,7}5>1|UK<rXP>WE9H28VpVrp73.L<GGv6e>y!P*[4GwHU@h<TcGt%b>7<^S!Be^iM#9/q]>^U8E$T7.2R;x;6&m?aaX9Gu)k+fS)i!!VgmH2U~%%n"[1"0&q:-i^nMS4YiG]K]${mWd)WqRK12Y+:o9SMaBQ7M)BD-!ygIs%Xqhg<u#ZKW=m@(wg:
L6)1NZ6tML&F,E;>Tzufx{9OfYn"n~.%f!p$kv5@mbGa%7`TL]cO*vT?DP9U2m)=l1/E;QU?EDz(P!/
Z@Q5X/s3z(#22W5aI4^g#bD)LJH$C+TJJ4#z$-.rau=Y%rjCp5sKge&;9Z%MyHpEgrxvHR"r1)X6gs:@iRd$ySk;!35GR,c(*7_6O9I(F3$u%rFKVdrjp^_?0`0c._V$%u^($dB>"n^!"0iA!aT*utkj(5bc&2W^uon%N~xA;W2kYBL+,BkcT%Uk
(%c5
GiRSE}lx]
Qj0`:*Ve$=N/XgC.!30Ou8^YI?nMob)a`-h}%E!^ZCV&D>yAXfQUMD9_wVJq`5nG"IF.>4>&iPmZZWk@ol.IHb_BLki4pCJTIhSWB:/IYq";o*N:i%3WLX0;_"+;#6:z.#Q7+,OYSc;$le8G=/j&E#a4W"F0sx)cU$y(%is%[6,j?<kobwbcV=(Y>[_[+GCLuY87-^!r9;?%WX
[?_TI7u,f+HoT4Ia%:HUCoQ=lZBDex5)f(!+!J0GD6]E3b@==8
JI9G%DQ]+SVmeNtKgWCI+3@6KT37"?3j$G&vO?DY"GU-@X8D?E5f/5jv^ENvNHMl38][OtI@w9#^p;0uTnl05l=JV2
Q!Oi2QH@XlKIBPJUj+U/_r&e}ggDK#+@(v2jk"H@9
m_Pe+>BEvu>]*#iAqi{v4&d#q89`NYua[u6bLTK-i0EheHg(]Y5WYlK+i.)!-ALuARTi)"
5P*qx8YXSh.R[nSPHdT#Hj-}]X6A&bn,ZVs_R5T$$|Zt##)Bs|_9^=IO-Ip_Q7dTBC:B2<EAuiM/_PO:,,Ln<RO%w2nD"_b#pS@UQoqdT&[j+vA)kx3-h0:
f~iXsxT:h?h^iIm(/
[-V5(VptlE;hL4+gsIs"U8F?=qvIfB#
Q]@?KGV@sfG@
Je"LBwV#k>~T9;71G[[u{&Y<;G%,f]HO[#XTO+NUB9YfXn~
rc;H`tcBm;scX!e09_y^lKh/#K0?A(|:JtjYl=CSFp7tTIkYP%
16VV={xMS/H}rc4`IO6g]yyxD3ruq],Bh2Ztul*!?Qb!xgl<OZ>bUO>E](=A_g,g.|a$Gu8/!8=4iI;rjwcuybTX4
eI4A:Yi%1;=[_XW>]?[(jtU#c_%]QB<k]5%@9b+>fN/El&mRn)XTJ+(`2KtWx|3,o#>=G}7wedTbbMa>.p3M]nm
YgEV2Mm<Z(c:lI<P:TQmD$q/t-6Lb)28AlKHeQA[9~MXhqKPH&Ax<N.hBP$Lkv.bOI:6@,I^a2;;.+vpJXp_=(iQcf/|REkCS&Tdke_V(w5paQgWifJ)>[8xEGPonZU^@Hr&n50viql
IU1FkD%jXP-tZaP,m+
<JCwO7Jwnkn(w.{/)r{vuWWeI5^)]Bc$_9`N`BY2l^`l<MlSa8ig+aJy*1e`.n6&%Ww*QmrIwp3=YsOe<V8/40qk#a{hVF7
z^lULbyd]J<<$:"%0=m:c.{Qplc2uV}Z]Bt?t!zeb*O4aO1e1Lxv>&Nh9eJ7-u(k`(%FsD+TP`6;uiu-^U"fiuxx80o*#e43b_"lb!l3u&CDbW8"?J-hem(]cULaa!xDG4.PBiTK=fUkz+&A}:Eh~fpS32}.;@ap3er`Ke
1_qeLN7_0p*7n!rmt`iR8IDlp,YwyCsLJ7%zahO|R6`V:urdHrO`oZ!Uc4>c?.q?4Z+wLorU5X_JHoDuO}T~E%A:_ziyE;+jZ~)h5}];F>I{a4C~i2BVgZ#13GVx0ABn%^jNkiGHT7pIXqH;?8gxh]BkW`G%)Dj+jC5ZD*yH2R';
		case "ar": return '"c0@iapp=)Rv}_%0m#+1/dL;|r<82h1q7e$+m&O9t1OVKcu(Wd1*,Sy5MO^e_*8V5H>A|>0ba@6iXTDP1lRy}_P?|[X?/bLGl$zqY_fby_3Wy:Bv`Y^`WTkU
fCujDeu@K>Q{5@<!#EJiUTV"a~`2A7w|$FiRF"rar`e15kTtj2qJ0ITtL[b]pGNGWH0q=G3XX,wtH(yIx<=(J`@>l$d{H9yds#)v=:NIBX/0@hpZ9QI&7-=s1(R_EbZ.os`wanW+i5
|?(3NAIw
QTH]V4uAwwt:ZCTql&/q0~1fKT)LUuBLV"38LldJ4rG~M^F%L2&$_Q.1Fg"ZROX|@"=DkwXBVE$F8EuT!Mlo?{A8f~Wbvz8/<E<X<K-k2ADr8s3r[vV
E]b|t0<n$M2JCHnA
T4njqc#qJ6G$#i6gq`R=5AL?V0H(A`mS@<i%&152|6X=yhy!|48o
?s]w4T+sk{cW<6X|=X
C!Fs9Q^+9Y=*zW:kYr==neKDf0W%$]rJ
:VSjF9K(^EC<GnIXprPk6NEQpm^K6#+[bPA@-EMTX~f8jdBsOrcysjsP4cqVJq0P+XWm7pE!Y}c/+Ghy_jFb`}NW@@PqmzLSfrg:fOSsqbN4QypTni:15A4gDT1}wHT>Zum,JuEsBBpb&5kN4QC*cA<nKQkCi2.fyt6eCfnTc7qQe,t#NB+V
_B;R.!gsjDKWA;,bXCh7M.sv])2s$4W/KoQYXW^>gx)ZrLqyJ7ct-_Fpe@tJFfPjW_%-ps|!}!sn"DX*gZ73_ZTJvV6,57B^Ds%$T?quNGsOe*be+bw[T=}%=$waDI!+Dat3B={i{XGeZ;z?Xm/fFq
6ss:?m@`+C)0TSv$o
vtc=8@bZSMMD!zT$*<:;K&P?R#SPZN
k:Hh(;l;xC7lg76S*0tI).F
t
<w$WH2[(%qSAg(O%!Iyxzmtm=C;O<!d)wh&ipcHqS:rZhsu,0"4ReV`<d"YB8@IB
T/A08fj}n0%
q/;gZ3lzHx_#.,_,o.,*R"(mRaW)WhO6iwpW1d,VyLX3LEAwtadF9Ft.%ht`FP5iwRL/H~04.:v)e7aP!G%9Ui+LlJ7]Qx6e(D5Kp?s];>P#-Tg(ojMtw%9jAIA>:sNa*T)Ut*`YX=soJ=KAiMHrS^UMmfFxC"qr52XIf
[;2s&xc)nR:j*PD,4otSqv*5ii+#":C/=/ruHl^_]3
cY]hRf6dzPCfeaj//UAS}G"CVdCThgp9X656M.mgxkLe-MZsU<*K06f%q[^OIHXkkaRV8X%vlcV<h*KWTG]%4&N,nUo,7wGt?vhq3>>hK"9JJdXwm>;rKT0N+!#cCc|kTcoVXX=!^fr0_4{HI!p2Y&%UGE8.l>8(n"+Y4w"."]u;]R"hIEpz(83"5[#"poAn7,9![8&f1Su8}^fE)x3y>,AqaDr,2m5baxlf)w
BC%WGKR]z"q2bjk1<&.dbC[~1`=wSF9&Ge$VE!NLE%qwq?p5G97%mxGR)666Q7d`]`#<3&ORZ71zN-l]w>
C,PLh62/(BiP+lB/%7s=i%#CRd_h{&iZ^<x.")NRCSqblw<vOHx+`dcwh(@=m(=noPD=/5bnH%:lYKAXalZ$vhGAq&vWn*
[u:FKnAb&L]{f.5@+58:WS2Q:;=1u;fCNxW1#<wSl7]T@WYof>L:EWo@GLm%i;"+qdOu8#.WUo#LYufo5qGjRz.u9/Nd8.Ke"y")C)?*it)+yc1>W*9Z,PgqU9AlRE]W:862>2EVQ+<CiG>PK1ElEzj,F,ds;23/Nmd7z)Z}cb#_20Sd.GX{I@df3e)kIF`d1Oe@,_9AHs3`%8d1,SV8/KFvVYYP<$<fuIxJ`?0fHyDDX*fKGSc?;_7t(%Z|eD^L%!)/n$^T&MsdHa!3N>0wS0d/N1ZPsX!Z7DmAfWK.@.EZEe-F
l5a<.?{=dY6
h=@:LqA-0Ebadj"24RSY)m3R"-GCh-1sX
Jqv:{g7>d@~fEd*!%=Z4
I60W`$by(8uCdED-KL+}A-j;:!v$83o5TmB&n%,!8-m7ao5hM5<D>*agb#t"aO19>Z]lbUQ[id%JMgA5w)HpN%;hKY*OCAPKp*KwnM;eOq[`mukL%@u}.D48:-$w?pne6,V.gX"EC)NG]Y10u1T@Sw_L)%A1r2X4(vXI
PJT14J/3y^(8&GVeQG?vxp.6Xn8sN(9[H6Q<b3"ST2L6!e]#
$a`$M)ntAbX8#)93`.G,9A[xHC[PQ(^rZ7<#"4xO%E.RbV*<>$]$ihnAHP>kVxv`Kq5#(cyc)lUzQsRnP0q6nv>*#4%c+k.gF8V%vQW>J#n;143:JhrVT3ShEQ=p7[r"^sp34X<><V@cSG:Zx}A2DvAae
jFL_i9S;Ui?</ik
l7Xs"ZPYM;v~aq]cQaxm9*QF!s>+Q(%|?Lq]10@.:M%_KmqypUAEjTsF:V+UGge~fQyR4*xIy8-xw;y(V4&=.xr:<^Ls=]*C+?[ng;YdWvo_[-K{k1F^Qvhuk3[8UoC9[a1WLm>SXP_]iij"t:kuoms&%}/+bO[b0>:

[N|35G`?X4B-A
tDavN.Re,A
0j^Qs
y=svoeCs$AH/]*^d]nM*a)6E6<)fH".g=cqy;"s]g9lU$|SSa08{"kR]t>u|Q6_%T_y$JCfk`qo;#Mr9?X.9%.8p2]PdF,_s@v?0X;euP?1QSA#yEURqaX)2bbtfstdnlJMWQ-Gw0a,6GFdt:1n}3[7#:C+`7v)i>QrcR0_|0Y^>]lY<l5C^xT-6y8dP
yJe<ktT#k$~<#/nK;D7>
++ZUEwCBoOKKr%RSrNliyF%A6^:.&iJ?#q3Gq17+Q>h.2t.w8TxvOT:%PUImvTl4<.%r>7y91"3Z_RLP5e_[<loy
r"i"lw)J*R[[?64dwC8GQ9&c1a,B>O1G2ynDF#bH~xK7+TVX
?3%qCfD@)##`8q!Jh~)Q)[iz)JE>*eXk_}Q8Ku-$h/y*Z.2QKjUIH1Zb3}m&hYNoA#NhCov8=QsmhE
Jx
8zv:vY>$DVD|mNI.lspo^Xf?B`7*>Av{gN<7!c4?QcBF/;CjU|LgOO7&!MKJrP+~hxCS`:n]c[7!:XbQZ@H,n]Vreds,HFwaI:"F<w[USb(+Yier/q#z[{@"]D5AG+#jHYHLvoS`TPZY#W#I_nme(IPR.BlSr)/f(yEoh>5
*9MF])oP!VJ;(E:(--=],qyZaw(WxiR+/]]IHU]JK<8<@1I1T}EgP8Z}BgY6l6SnLCi-g)LSrOdYGF;<up)U2LCGx#q2E;:I9"K$Kvw{y|:ra(.5gJ<=,-CgVO%?6,4cCgj|siOgBs<>B)u-Z&:
]=I.jjeCHHJ51~ChP,1,qXw#w><tB_#ecSc,cq#)9@QZ?AgVb,+$Y)6sGnR.+sF(jT_>S}jK+9[r]E?b--q=5{G+bW0V]!>qb8OziI_FY}wu+5lL!-iIT~O0k%
(>AxW!pmRZ9';
		case "fa": return ')s`;:h%Z*hoq40r?w/b.`?N_BAs&!4+M$6RVf1x__:L>(JM8:7Ix2t~K>tM$1Q
6D3@.X?[`w1a7N-&w>"=%bv{HO]GbTy@7zjq6Gk_c<Fi@%5CMZUPhyB`B-H,2Bs!yA`ww"
|;lmxmLMmf8^LCX!gKj&k1#b0T!Ao]T(g?c:yKDR@?6;vOI77k^ypt>$[BWy;mt3ccC_vdsvPgqC<q"t2P/bTR3r."rqC@eaSJ?+)(
xX>*M`M^g"Ro)s6GcR!0ZE:+teB0(e5
c$NXbcjYPeaCl*!GL21-,_H([:xV0}d$d~-gHrr(rLf|8y9REt5T0OZyno*2JTO):EbrPC=S+KBc%EU$dl=l[|#g*/GMclGHf$U>TB-Z@Py*JrXi
}YF$[&T0$$2
I[-)K),C8Ol){^+=Eq7w#hH"WEs-/
v*hhYZZ>U:Z62/J$.ZGZ>N/*ZF}TIDmM!1ZC#*k1zLJ0DonblL0Dm>4-H7__(R0k4u"ul<Z/MMN^ytBqvL"]S)49ieX
%:D20U7:#$^mA9!Y%V;t==|Aq>N
z9b6<$EX(0n-OZfXXC:G|@A3v(sP/Ti+D<Vky[j$;@1.Wl;#NqXnyOMw)7!>uWiSx]QbU+VR3k<sWT&r5s=;*5>_ZAy7`7<@g32k.X_2N++J@Fmn.,TH<n6(5alW,b*J<`/8sN1jBYFkZpIUcczQQ<<Svq,Fp/Z.Ak7`s2LA{OgbS-[6W*,`h)JEEZ?oFBcLH*83!%Vo4A`4vpvMR9hmC,t15j>Y1+ctBT!xqXxsPX2.,&[p"FgesaQ.:X|]!6f<!$F)j!9ZvJAR9Ov/Yu&/^L2nG#J;:Hb&fQO%8Q6C_3Nc1FCy!n;(w@*edOHz!0!*-3%/m%Z[57g^|QhgD%&B
tfKtH:pdk4)"O%rVmd[fEAO
ygBnhHu62O^s&h]KJ
"=iKkMWz"MaYY;:W<}KNvC;5jm0"`Xd7OVu_ZU
&QxEgrgkt1n>loQtKPPnykRw<v!*5[{xl4e?0A6d2i8=?w8.rF62>#*OUSW;1>x.LQ~m^*v]l+%(g*f5OO7V4BNw?Vyqt&/JF$Yt+AH>Urqej>NPw:/=_:Z,ZB$)65HDHwfbx`4a4V
+@h}NVD[tnJO%}Qp-f;q*>f1xkec)uLg6$/;pfAy*/^WDK_O$=#"dLw4ZXhsM/0=Y}hR?Y?76?:*nOfGND6-V)i9cv?^<GiUDY]pN:Kaew0~>,OPcqQ1?"N^EJUz6Ic4Zn_Ai(4x?^+:w1O-UZnIf+CU#dCv(6O_rFgdpbBCTe$|f8Pl]"jvr@?Dw[sYFqM@:}?STT$0hiMZqOW-m+F"fc8-5wd6K(CL@)(aSaxBCpKI8,tp1^UOjH!eEtA(eN[(+$?)7gp4T5&CKx-9b>CuF_EKK0g*9p8RsNOJ+%&(A]2yfX+=a}a3qumFeIWJhL6=tb$Yq.OZN*UR_;())j?M>302cU1fd0f~UMshX@[S*@?,mvNKud;sX@.CT$9`p2RB/NpqW;(0N^AIj^V,<nwuRs&fdrp.,LvRU`ZDSwf:e_;(;7H^"]hUKYebeOVEGzn)y
GIR/+/afUPrV0F@*(ti|:XPqT~5G]h(9Ey[TUFY{il2*EQOx!s"r1+5W9eIMAw;MK_,!i8?39^yb
5^Lb-M.3AP3`E4/#"krx~0[K>>@(@p%bcIZCMDEcz85guP<0k><"w-)Ue"W*gT*rFT_hN8#@`-X:.i*vC
CE9K5!WHA^^7Wf(:JiYeY?>VQ#W!tU0GdfPZmsE%!>
gF"nTXC,lE&2f)QdIM#Ay?^7X%9o$u0S=OliT51iaiduJ=QGdRN-cwYW]=As.VA1]n<^6-YM1a3-({t&7{3

oN.HxcQ$u8c/p)[G1biV<p
:J_@1Y&nH0@|!lb
Fy<S"%$F3Q5Ew"bG0jG=]`lbDzUcDi`ZoJ:.KoE[;}+re16yuj40)Z;[>TH1E7&jbJ:)81hLHbZq@jZ8l4T7>Mp^<Wft=GQp;KF_3t#*[B,/bj20w-_Vf#unUN:W
cIvP=ay&dSMGGqUSAxgTfrWUjy
g!-&aAkVG5"(&mmkAH
|fTg,hTNV8I9-d/9$i.C]gzEgj^.TQZ=w,Zx%)"HYudlt;YU_fSn4*BvLAM[f-mwuTDn=RW#9TR@Isx
j[Fr3*`NhWbRe<QDbq8jYGDArK0,d##lnHY_;3CM)#.O&_bE8]raDwBGBC|R<"0()Y^Z!:UXW%Vy])(;Do6X}_!]qpAcmEj%Nti^F%R41``D6yL.4C1
/5@j@$eFwko"_!Z)@KSASk90pkNWGi*&-Q13Wc=leqO!)RaOY$X`d=bNRmS_RyXMlgB
b(A<-i3&I>Yp0mlWF"ND!/BfE+,G:ogquRzOi4&h?5X2rFlv7&DYJ+HPeFlSZ?JJ%d:1@"c&1G!=mECLTLcm*Z{f1Q;z"=U1w"eNA(oQs5tCB9X/+.87:kwvs`3EQ$TUG>{],RX2~9XG7BmR0DY_(QZArm5hE*tRtV^<qOl;DD<P2Hn>g>8cxrdT~_`M8XN0d%%hJc=m)`o:`Qh(v:7DpT,e;v^UZ#+CD!rr-]iqs[!9D+YVq)B>K:/yg=r3Xk5lZ`b#AEVv<sOrd9dW2=_3u;@O5vV0EYxXEld!7w{:t0D*3(FRVVjV_2x*V?eZU
_OQ=-_Q_#>cZ#YZ=k(0(U5<!yqe&1dN(xPEV^V9?k1pIi.|r4Doi0`ayw#3$.D(C^W+eHY&:Z$d#E';
		case "hi": return '%c(KjbOZY-[xe9CW|29KZIj-SEb4gq/xt)R)bOanR*W9gJTex4jOyZ%(4QoP,o8YRxvR9BWn?]];F@c4*VHS2?Sb=m9^[E%]d
a;Ak|kEZ

s0g(OhivLQc9nnby#eEn~CPz(9qo~UE@fyR;b]PFekfEh@4Y,=-d`O8wpIMiGw%^u*2[tlKteIbl<
d2g_#66ak.v##Mqb,<9"
>$
_2We:%CXoZXSzAiPaBcy1cM>pGt`aq/=#Sav-N@o^P7+z[&:(`HK&@
.Kl(unT2
wKiYbeB(k!?0p/,-GLx6<6w"n:*Ve7C3Oy*"k^("sFy_0m>?TQfi$HxB^8RZr*^P*w#*^Gr2T>ymj.`g^-Y[4<H)V7,h
Q:pe9l"y<#xknsxgcF/zAd7-g<>0aN*Vp+SZC58_l.)PK0*D-=N?I]<:#<3DXXyNA`#z0]Ax8_x0u%.B$b<~eS!4C0=G<mUhfLNTSSB.a}3&6ixtP%b"/Y!6)O^&P*-W?+5LSsu<EA4E>Vd7w]?j
T2ZfAd"(3k:.S=zMC1#:u(4w2L~!j.0mlD)CYQu
?rhd!S49+e|hO_c8]Yj^aGNd9h7)Bs;)zG}6(y#UR$SMS?/6SIhGqR!2r[F&rhfwU!Jq12=rRCo8|`z,*;NqVG)UNper1eAu:R/D8FoJd0SBw3C.r3{*d*ZVGg0em(oN
d@wY8]x!>%KXrd=cIDb,b2J%j(a$kOe#@
&rhb4fz$R`"oqd_)xJqpdc>)![Jj>[QOQ(T_Y^oFEZRc!o.0>KyzKd@&)J1Vu2h4A)kn_}hi$LmilD6
o?p^owPF+l;nX+X|A7`mWw.~+upSx!K@sB8*kOF:?6&tM34#?@__Rcv)#ZVKT|Qqg3HCtPB&ruw!f!i1eGQCk<wQvNd4!j*k>A$*=G.SP`e3J.1j_|"e:(pLx8Hf^~]4tHeFm>0::4AzN6!hd}ZO8%EhbmO
;W]y6{+bq`kJWHmAOqAPY6n?#Rgxp1GU6_n7DYTxrKgNYKo4@Q3d&I.^*X8R^~%;1R%@_zm^w],-gI)~&JONVmH4d5YmA@%:YXF+7~*E?1X]&M37UMHhHsR5uXOk*{->J;8R#DfN"T9/(]mW5EG47T554fCC5~eB]Uj/d4yW2LZ6yWW<eLd+R7?}8k%V8EO-kqe,EyDPNf7Nyz>*8,s
is8BTP:4`m1p3e.95?36nEbjea;Q5FVC<+bsrIKI[)u&#U3$cFlFXEH&fyt^9kEcb{2cP0xHP^_ZLe*/9"Us,?$vo@@0"%&B2d"3XimGfp;`_%8j0]EHpc1W8jkUR37_/*x%$<_],dQlGa/";yuEp|$(B}czm*o35[;fgx;Rf0@:595a(D
<_egf!DaxF#Oix.GL&`r[t2-tbZW/1DwJ*>1(!e:j=Y?oPNSTtl%XVxCx7^Ntrst<5[tth6vn;tML(T
-=3-]JJMcggqe:Znec;c9LEsU3-mnc5m+
,:&SS"+]~.n[P!~7$B+j:B&:L^>/2amN@(qyqh.Xm*qDgQk*sBKG~PIdo/]x]fY#1%rc(D};`V)e0,Pi&+_6>=L&I@$,2tdK]D_!9f!"ZEi$Yb)-z/3Y&&Yml.g]Em%6-U%!YfgWiCij
0+N0F:>y/y/o!B,u0P"M&MTClH<A#F%XelD}dB_hH3+H8WKsqz&zbm;6)p%~e/6@9-WO&LDM(.8#oAM:K>TnQ?er8oE8T`2BFhphVive``PN2EONdO(=yJhojU3F&[3M[FxGoGO(q=fG)T*vREG[C<
wFll@0SVSF&FkuuqOrMq
iVw1r}qr2qcsNsi2ltsl(?d9[QN
GQYh
NtMBz/jQxxVL5PDTNEjVf<FjZQ]m$A&ayH/Y|?)GUS=edU00i-;n5Id+[1hgrv2]cly<%gr`>UQw,vFFwSZWS9*a+U
8s+-R-PQdBYEQ91kYXPR]!$Zns
>x6@Q^ogh-mX$5LuQ-vZ&emf!O@=Dp9HUy-]C75X+:F.=j2<N@9u5bRauf@sEHz5Ej_qqvVE1GO#:pG<%I
Zm_xB_5ay/]Aa^$ZYv.Y7dgA*AUM]KrT
hTjP{?^FW#5LDtC?*iel}x,=n?q5|&UgM2#W#_%!vnm.Z,r/gv>OW>_>4Kr.|p`lUMtXM(--V%%HJC`ac*]v+q)E<m-@/,hG1X
(_^e>+F.-I1A!jNOc>rE
2r+DkeYHk?(.!4>+n3#qgIY*gWeY(9s%HSqJFPMxn+q7a#B>82zh,TIFt8h--V:d|1m!nT;e#.d.FFC]IM<R[k#r*j])B
q;F.^K4m)A<[(#22Rk!Fx`1BLiWOuiypmgz"[At>?@%+.t`0Pi[)H"`oI+0M|kcJXC,w
>SJX&/X0<w8nlj2JD@Tb*2Sk-4U`<j)%7A>`WZJRr
4ZC[b*Ry1`C6%{#VGHxy0{0G4aZ"3$.;CRf^%Jk9bBHAkvR{Cv"L^NqWJ-hzPyc5QV;V[l]F)KQ,Z"a_y3GF3G1vk)&EJ(v%G?lP_0*`Cgcb
)?*w80z^nS^?]$>a!e"%6;&L(#TLkb(_Ef(w**c4sf`q1jm&$[pywEMD3d2-Lk
;Cp2Ag`rp)Uz/J%l^<#ZC`*B-(R_b:r_oJ>,oiuuR|jsW>IJ;/luFQ`v`H4oAoI8UChUR(/y(`P>/</}Z
bs%!x.vF`>AzEM<Q2J$uD_s][;>a=z.kbO
,GTiPfWnlQoPBShP<WrT:cL8.D*x9Ps`M-AaxB=Wh/Iks0Pr(YfH+Mkqc_hHKRQ$B_}f9U+G-4CYE?k]Eo9d5!?L$Lv(q4|LM."!ypc*>n=3vEz*7eTo-ooYE3=d[^}1*<(uax(O!4z3Ak}Jvhex4&(@:Re2~N]c>shp@CImM<vtYc&h/EI>GPk4Y[Ug{CtJVX]T$*RXB`+oe"Bi`-(xvn|HZ&DOdsRCFG(2IO%L`fWjdsyCif?2UP0y6*IAc[h<<v,Vh06B
pH%*DdAh/?
#ymHzJm6ju9bR4;hbE:/ckE)}%0?JMx4WIRThy-km%G<P6`YRGMLj101;gziR1U
xmri;=q4=?6hGj-EqUI_HQim_51f@Tm:GM
b3kth:Kc(v4~Y,j:D2g9t>5Ny$XH#x&H`HCOI[y#3`jUvwf{FeGaFOo(<t=>:uG+i0V4
W`bsE!}g1V3=Hj[&xD.xh-:k]l+yc.Xfy)nHjf*2%,`a[M#C<(c/}nyrBU-!N^/WyR0_J9*uU_Moapp4R+[[NY=*tU(PqPuFq2=@jp_nU*^&WQ+
|Q)=:R>[sTPLBe%YM3]n3G6r0dT>]`]euh!6ijO:P<XufEp(3qW71rs.Ca%0W$?s":Ofc:On@9Cc<g(SlDt4$4{Tep|@eR|G%E8!qQ["h-1bS!:;&-uCc+gn2=@l">RE",n)O+Hqi`t4|V~_U]9=xRk#0P?K^QA(>XK
EwDu/F),XoiGR&zICs22H8y">GNDTdLr}DbSI*MCcNf`wapdj_=II%]VNv
1ion7[GoM}ITB%69!0kHX[#6lr0Q46!uJ/];V:0@<<&S.5Rocaf&#M7p1tM
U<HD/3)Y3Yk;E)h!EV[tI&.lAHg.AgTE^5u@i^(WC1&_pqxbixYSBT+0f&Dy2bIEs,1:_n,3O^#9Q3y!Ih6X#=Ofuc]gVmV`PQ?w/-!&Sy_C)VR3ZUhq-UN+e.4%
Ssv2!w2K8M+MgvAf-t=j,Wh:I2Gr3%QBoBUs`4d:)>U+{!*xg@hmlM+y6uBWo@C?{WS]?,o
<E!$TvC[~EzWOX$s}]^$|y+2l5E0WE[AiPoakVTnz&hcb&;!FroV6,YMx7Y48M*Eimb)Pg&Lm%f
pK`Q4py;"C|%4olub%A+Z!/`UER026&U0,?@T^GJg/-F6b=L
6n-0*zxz_J^
sEv3*[pHpTu*%gyMa.KTs?:)[Ne
Nk.DMQek#fp`W
;a[gO&_Y/*d%4x-p8t]yjg)WwO/dXSvX!^uZAcHX]BBxudyFdH';
		case "bn": return '#s`KrbSWb.C,gSia@E;3nXp&+RHebgWHttxQ!W$o2n8r>+2*WgDEM0|de^X&k
o8uUpPh@Pg:D@qf(O)bC{0n_hl<Qkc"ufFed#Cdk@]$xXvRvIY%HZST2)5)&EH<
mM=L:[C=*5&`i]h<]p~4-w4%^Up#|30n?e=H<xMX9SbWa`xyn&`
wyV_<Q5O(p)nI>
G:Lc)?<9Zh,yV8ba_(uyBTu)@?cRe&fWW*EBXr%o;nU2gvc{
L[tYN)_nT;jhG"?P5q>7lBI4sjp>$F~=y";p:dX8=F[itpPVaxks@uB?dT>2"fwpTX)D4KvIF`h!]V,O~kVTAu_$5%p7:NKQ]H{<1](Eo]R3x+^4aL<C}W&kcyEmaaWu2^03}s*c33$a1tCO}``<(S,*thUPZE[Q%C:vjQA.P#|o5$TxF2%Ps[k1^E(8SE]1
4CJFM3N8jN:EuQ#rLHt>Lh;+?=2njOkjjZ:TVp[3(NW0_^D#oE4,]=$N3)PCV$iw<J[]K.YwLe<3`"D)K1Xs;Wdirg+}.{r2_tA[5tf
S1R,^pj@KUnLq7WEcu46=
*4b~/S8T8d`{Cl8:Fs`>BY
li:&;y$mT+Pka4T"}lNeIsGDQ[=WUv^"{%pd5^L,SwFTSdfOb93NEiq4jAqSJ:1tY^Gox-#FkdG$xu
)KP>@95q$0^v#"fn8KG?:iP.vOeAea22VE7?FS;U$`AaY#?17r"tAQ>}D8HVb|`t"|RKj<4|N{"7-:3)e#28
>$9G^$Qob/DmM/cZdaUpK"]9X$[attfdT$+)<5Re~D9>p0r=iJ@E5%LL}m
<QJ[bOrsT%ah:86;;b^-n^-K]atii,O0TcFrB6289x/DVCL<#^hxRG4Yhm^{
MO<k+:0j!CTVP),PnOb$=,Aj[]^8!DNmlMp!{5=%q5S+KOFW3hrp!d8R[X{6lOQq2HfkTk
dfd;wiD5i376IvF2t9o#,}lf$T]JkT%-J-cE.=O6,|?/t*#NR"q]Cc0t+&M{]Cm:uF2BQ|xliJPTawK8cJd
TYZ4mdxH>0unWvxhiJTdi_
m%V`$S-(LZ/kWYf$#PLhA(S/jXaQ_@%_SuTQ{08eprnuih-*Cfa$.QN<t)xCwh`Rf)I.a<7m*9^pP--wic@r9ThQvM+6%@n1;d<2y4qT0L{sc<K]mv)4BaV6b0p1f(S5{in^OUJ7zIY%[ZRDLpB5iivp%->LRb+euMpIvz&<KC{h)TGMc><W8/0R0Ua_naEEw(Zx2!DaT+s1D-RckWgwd/u:U:+n(R,Z%,.?l)x)Lc^r!x`Y,:{[`$QR7g(diEi*|n~>l3KM$/].;21=oOT@1i=[&?$WUI!LPyBh3sbGa1`:cGM$(R!y:D9TePy]cB^f2%I;Wown!8777,.F?5aMr
}Z_FM/a="C6?`df9kE[LJ*<lpy$aN#w+Tnw`H&uK*&/PbxeP|uLAUj$pME`nIQ2d{x0C,,LYLRhJxl&o<Q48R^O*w05#@bb;U#Y1B.YQXHur7/|.&.#XDd(RQ?URB?oBI;Y])7Y<qfS#CN,oJYg)DlPE,M8sTqOr%f5x#Pz@u#O/l<Y(AxqWF^u]5ZpuYB$B5u
/Oi{?{9^nQyq=PQX[s2_q`^fXKR>x;ph,2s<Q8.Q<PD=P3FmEq?2^P;C@ns8A5G[(SpNYUM$$G;uJA0y1#UuYu,r;:i>HdYnJ(9B3h1R<,cFkbtM@YM|g.)s1nD)ABYeH_pHGM[8=1<w(s7rYKZjKvIW<#XHBQ4^JL=`nTYyAk>f^Whv3Cltv%QKq]Q,i@]`Y9x(;N0P2
d2djm9xlu_y{Xt.VmE;g>rt
"vOU/74n1l>#*
#l
8=c12nl%or(Y5@
&)&z01`0Oz"Gd:?xQAqpD8Rb
%plP&ad3tUe*`?%+C
<35h^7t9JQltuE
sWi|x6QPS!w1Lht,ZX_x`h5r
X"FQrL`NzdXI_A59K;FTQJ-)I"|Yh*SV7gZ:&*cVhoxd@ORxCov)ti:Q4q(6a.aS3$2(BIvDZ<*s_,)0TQ+h?E?bGVF]oh*Y4V
a
__fVNOFOwMXE`>@sR=sm4e#38ouJqs3uRrQ<[R47
n@lV8sQS^,
Zbn8*87,i
2Q%+gNnH%0&bQ0KiSA@^qxbSP$0]/
*/rU>E0bn9IUoW$#Fcf$p{@G^noh!OMm,~={A#hajZO,w<N2.ojXHfr4$,LohfiEQScA9>m/HfMY(N7%Xrn:Yl^uRy>7cUm:/lSnR--PgRd0cz>XrCQf3Qs:mBPd%Y.}L>!Sfs
IQP
T?(Q.^op#K3]d7].XU>OZjolj:+[=-TcBms!:y+;y^0Ohxv_S#Tmi*GN*_fCvQ`NTePrh<`?Eb#$65?(SL`OIZj@B.D*KVqJTq5o9x?EZLFh%jH.b?ChhM_S"h*B
S[N321W|%Lj~Y8fqCWI:A"1GhW
e6pEI`vBnEu#9TDg,RA0h]fnUv:2e^:ao"U6h9)nc*9vo9S_ktf
3:k9sB>T(S71QTj67Ups!=7[ft<[}9=A<;iH4#SxMA:
WtiM$u@F%v)Kc+VZr,b1rbwUQHP[^"n-{)(5-_6@jTG5+WedJeDsfu<O$0]#RM@+d>o
d_d%OMuLN=)7$9-@,Kw)EsejpC5wF$fha^:C-7_i)+mLj44i`t*/ygs>%=G^J,*.gC4fYF^eHt+]tpwCS</j7p>9uU1]#m}
4V<bRn~2T*AO:fvYR#.F?!cBldGW?A%?`rf6?7x^n;<#>;2Rs=7!8Ah[%$]v2%(Y(p!]xj-qo<^aOx3=x:$p:0

E9N2qk?)^JR%!;aZG:m:Bg9&.c>p-aXJy]S7acr&yhEg7d]K9BW-n[8+FG8y57-%k4+#7Ej!|0;G,
{U%?Dx}9G6LEjtKM(mTO>:G`T:Dl4wvBSnJr[6NZns&gTsA)A;7;dK8hyU7R)Ns?^f{^!5Y6|EPj:+OG@.&OaZOte[!a}Obu)JK9%$JHqa(Q9&GRBE+[@Mm;hdCg/W|@[[.1-^v<Ma7lM0X:2C8V*c?Q1m|iN87Mdj:Zd
~j|onFF5j%ONWrbiODa:!QSJ
T9yPCHb}fb2W@D?$>@#bfOWY=F=[ND:up94Ixb,k]!B/c*N@==k^5^"^%
98n0TRp$j7<)1vIuFWS9CUJslcpEt}aHYNks18eY:Ci|6e6mNe!sN|PbeK^hK#e]>xyRw%JPQ1c{Y?Zo<3^akg)NAnh^)a9+kQtv&q5(?S_q2"X^4a<1*F6.S4;IF8#X[]w_6+WzI+M}+o7nS?D(?rHv<MWiIp")$.H$[`IS8~GCAuHeZm:K0H5(TX+X>jU`3qLq1|QREF.$Ko9S(LL&DAbpRd`)!h*!Q]Nkw>0{0PmjE6
fSn$4/@RrP56&X6tq7Agn6FM8+Fj]XV!{IYc|GE@@)n!M_aA;AO`8<m%[I<jq9PoEWc6^(4+8N9!6Q%G}c
,jX([M#aCTM=/@6B!&KUQ:]st8=%Bt!ey?OBiAQe:Sj03x6}&*TQbL:O/nuvFRH&Xms)@#3=nZIy$nd2]IgB%mNI#bOBGYwr6Uxq<1V9q_s];/?iv
$?c/x~>Trt/`(0,B48DVPT]n`A`8_hao?/>to0dmD,;r2~;^U?mVi{ekm`H[%EEA]+0
K,g$lD^T-]Oxm|;Y"ts#Wz.IBZX8
jK[XpyE[|;N*3hx3|Gn=iwUtXs8Q0nJb5A1`H`z
tR3e1o$AFY|>XlP47?"QiW5Q_t{-Bf=,7G![[=1O;>X:n/N
:Qs.U*z;~N<.7m|IDrM3]4g<lRIL!Vf$kvS]!^-amd33!Eb5*tv';
		case "ta": return '$s`V3aM+N%greta4X(5(Dx2db8B#RnR"^NQqr^6B)>.;m-,B.-h?*%4@S_nj^)>UF1M9XER5CG8d!GzWm#R-^ngS.16ubpJc<w0uzw.APm
cBLKXc7YBoa.^0R/bRocH34PDvu:Ryp}s0:CX@]2Jt)Na>^B:M2/#6w?#@.uoHb9e:C67nEnOf*hH|PoVLgA#XiqW{eh^#UyxBe4,.q)VK%NtU]/K7vz7C67O3s25|Pb:01/yE+Tl+_Vx"(J2m-WhX%RfMfgA
+jtJ.}%&H&$yH-9|iFm&V.yg$SU
pu0]Nkku&VrDEx[gn#X=kPN)XtuYW[GQmCm*,=MK82fQfEu"ZJfkHQ5dVjXqmAX8`B7-S{.6kyN^_
"xj3Zo-#`nG2Mc,/UN[K.<8JRA^inbz%cFrW8Lp#c-KCyGR=D(EOP!@hT#0n/9ueiQSaHzy68<$Py,Yv5mrJ$zip.A2Xq|LMt#hbq~K[@RFje=L!7EELgLtX=FDg_EoG^okOYz;yrK"l?LW-[nS[lo1Rw145){Y{$g8Ts)
m^%x|m?)Vj*HCO4
G5};Z;e_.e[Xv*{U(IX[cP{D>+?+Gj}-Y1]O{a9OLS81Z&a:2fl;"fLNQASOxqs&g)nBrOsC;ZnoyI*C@%wM6o1%_:/-hMCP>DOC=)u]@6sip2u6/q%-1YOU
c=JvdEeE<|K5*aa7X(1zG#`][D`bZXkF%b>[F[<G5tRyl67*QjhPtX,ZTUPC+80am+E(iJRoK]jHl&a6e_&UW
aIk:VY59;x"A1dlNasItg51y+iilvI^,],+n$
]<ZCYyp>UV)zknK=pyL;VF7(_yX!^>+co3GlSmK`XfHsZl`iy3pwGqp~h0>os8t(<rU<[0alCf:=3F2=w(fTRelXK@*c5d]-44D%k"sj
$UIZF]oRg5.B8kwp`Q?>Io?LDfU[|(w>>s0`nN
;8_WCbYa1AaM7`X?`)]ILvD7W2uqBwjo7NHC4Ml~(E^04K<-Bi3mZ/nu;%>#0O`hkm4Kbr,{/z:jla*.g^a`!SZbPk$`4):`Lk<-OBJr;c^G=<7/R88!N(!iob<piwYk_;^h>w5yg[@+,QTL2Up7FQ/-gTwg=HPRc[I(?7wjI7+UK?N[,ta%5O`?0V9Ui$SG=WOq7br!li-qE!$%Y)HEkq.?<rPP1YQc..EufRB*KG#W<YnFqAeKaI<o[W#IN:hC>`TW4NMQo2.YEw(SN?Z/=mAS(7v|>d@~D|D^#dr1Nir%ut?eTA[oPN;FX,F*DznVQ]Zy?0yjhvh;5o&{O?ak>#dBi)k=;p_^0Lr/3e4D9loliT0HFdCR=%V[bolV?/*x
.j=>)j#dzIOZaD$f1.mWGZD*n4a.e&ucHPSZ(.#5i*EZ^m~8E+NdblDwst~;U<k#ntF/Er89$As:{1xs;.U^c_Y,%)cx!1oJZJ*%zcCLMY.Nrr$hA2d@oJ=k3oJsN!uUFcC8&UE!1Y>9U_R3N.4lDUL9>1rYQ;`-d+@-;UDR+hepoB*]^cs39O.;!Y?HfC_QpebZX$3ZSVwL8f;sAD>Y
V&4PY0+[%0%YpmQ/S_<3LPCD_WG3:dC$Ev-e]?VxM%*p9C,S"=Q[s8o(HfRU?u]~IIpVrv>q0xOk1d2r]kZ9>j7tDtW0q#p>.c<tIga)wx*.sMRL^`*C`
M9"O]l*)m(U#3NO~DU-GC#mBgJX1p~q~?$/[H;[$Chn9Y-wTP3YU"gwi/Um>fg:q.BON_B.igYK&Zw;bwA0-Vr4+3u6Cc9jGB{;p@SDS4GTQT*E9F3jJ!LN5v[vEb$6&Z@&;>|ZPp&;YnAN*r6"~FjDkW[S4nvqTo71HfQy`KyO&qi;3AYt%=cPA)dEosA:.6;?;&y=kfvv4v;/Zp/K=<4,DsJ
8`Rt
g|jE7lr5idSlqFH|ri$cbrg|!^6!HKZnHUEGgoZk+=r"tni6l.7=[XE+G)a+cm_+`W-wx`^*_TSe/b$p8;/??F&h-1o"5v
`>+aY)[-7*X4V1VD{x6IoT(ss#*iU/.-!z$5@reSvdh#ND0,ODdCqOS,>D8a"kzJk&OmDn|>NR[s9^nT,g(t>>7.Y<#LUC}D9wCC`Wj=~?es:I
iAe+lk=J]:)p*^oZx,bnyXJLsLeZJra*#RqY;a"kFvnFip=37@g:c;l=Ye1Gx|)-8O+O1Ab+PZl^Q>Sqq%2FY(S7.~*Ku&8q;>
#._sg^dNgd41?*C!m]q&jyK7,m~L!Eej@i%hzO6Oi4PfdlNjsCC@n:n!oG|Uu_JqYoEy~I)yCxNicvvoH*CWdwTs0[V?/L~<?C17]__K>(t=.N9->3!1*i2dnCl,U
X8pom6IBVQ!iJ,4%ahg1E86U:>+15rbRLXpIm,lU[^hTEg5,1r3^AT4:M.Vo<vdos`!3804v%i9q@lLDSZ!lw;fmoU_b:.F<>>)P*"SQOtyMT7k0Y0`B@ESR?Z(Ui&tDe#Y%?&`70E}O$SRe&9"l=pHYN0J;/]@CG!;wT9$x@#<n{
>j6;oj{+i0YZ=gWLsh3/FC7/>4c7unVpx"Os1_8MBjk=@.&LP9.aM9ljX>sGVhL0RZVG$h>AD;~-p2F9X2#r9/`rv#I
|KaI;Na8];;eU
l,z8SA,Q"%$mvV`kBPx5j+~A%E1fu$[v:r.dE$6z!dZiD4[EEDjij!HoGnO=ydG+L<
c%wDut/Aw#-5q$0,*Q+:*dI
V}<|*1O{ZKm%9#:}HbG:g`n,=eubZ!<C
5&[9`S;#,%2/C_@)03m"6F*Y>OR"6$ztK:<Iv4!/W-r@b`8s/YFHT$b?Zm~t;P.=
khX}_)6Jg/y$,-3)_3lD@P)sxdR<P0bd<MdVSe>%.8V0@qqo,15=L8t64KWDt3nb1V3Z(2+aU61WFYk!uw##fwjaHr:G2oO-[2+jM/R;IF=s#RJ`^_NS_M.<`SV8ZObH++;D.r=DbfB&o]&RYs;t*b6O%vSHA]A/e<".LIOwkTXk$Xf[wvX[LPmgfwmTUi]"Fc]}D9srK;^$!b229noTDlgTJ]0:sif-8edLR+3`:IV+L#].4FOFhN
=)l[*8|MtTuJL<vJ9Bf!r45B+G0h!vA-6ss%_Zzwv
5aLQFU=K<
Vg@[9w?1C(de>o1-mop=4w>nv#@`&IV$2EIhJo["of<.,23nQIxr^4PbE9[:M`bg<xl[z8{Q>l.(Wvg5BZMFG%VOhs086Wfs^uk)I=5$fr.4)]4!G1r[mFO*u3$]].%yl8:KQi;6Uk;%?KC`0="f~eDR0,Y(-h^0-4Cqpi]^*R4]xMgI|BbYyk?/F&2CFTB$8qMpyaQQ)Bw(vT6T+w!d6=LJCYf6nj-0~?I(BgPba">';
		case "th": return '!s`G&aP.7$e7UxifiSgcOFGu=G#"@0t2Q]5RWP!lUJ6"E>x#[R?`g&du]QBy1
eo#EZ8?RF.o8R$tw/^Kl>
MK+s"A4Afb8,0^%k[]Jb9?E7Lb9?W]ui,kq?J-BtU@FTOo"TGWWtokWb:`i9uXa<YG
w|
D1L<^!@qGp6Lmd)RxV3FoP<&k+x.}bA=lj.yZOVPZJMpx1!w+F~f8l
4pP35,Lp&l]I7?<
3ryB2odei[Yd_aktWa#P7AMWPt0IKKpx4?EDp)C+H[r^d/C1>WhRNkEn^eGZHbW]HGh&tmY![prwg59}&GQPZvX0FdhJ8CW
_iZ2T}JJ@}I;m{E~8$4t5LNa<bnY[D#,QML:N`-{MuL%G5m[jrZ-!/"_Gp#}?6av-|Y)LPY;4cqM8Bd_#}Qs:{EJCi-.op%hAH,|v}E[<?hPgxsPbA;do5)>84SQy7JrK?"Yc(e,Yn;faIh@?~(`:V@QGe6n!6>Q.GTa&vyg:99XgsO<T_]D=Ny$rs^n4w:-$Y*DYZ,5&S/%0|Q@<$ZXM[i6<t]@FqO1.1d6m;PQHUtm2Y"V6]pLE-1T-kYDp1a)4jEBS@w(>xk+f{s9p]
S#VDFok7&Pr*(oHE3%EUUc7i)Qxbf4O[
WnpPE/*pQM.!A55FabUjlH?fZguUDJZ~]NN&.|lX+BPX@eWv;T&42UD$="e<Sp
1GT:xDd%8_&@eAPb#%KtCjt"y^wW"f
yjC[RK?dPH@h#x45h9n]5tjyP4_8PD_`.{I7nGmTo<?Z`C90/uMov!a-4#HqB+5C]_5XmG*Mi|_K^PV,ZF&KiB1/RoPEO0&@qzr1_]kdhp5(d-2`>w2.cD:J@{Xrry
<tjl=%[UqRYP:`bs&/qSpZ9_0x$aVbbceH)hq6~VXyp[08O-[dpo`88OsPm]_.`<I.,$}
F#N<I-T6Q]KV}
,`!J!n:l%w^/lxh;<I#.c@Q]-$pM.36qFCs[LD$+@H#,U($&D#w)qQ5
gFVYISR,N+iJ<0(Q~QTx]*;TE*sqPwX!bea<jNJ+O(fND-q&b1.
r9y,l9~FdVGYn:D1<bw"uuN(#BG7nh4DhDpFpBv/,AqC%5I1RHZr5A4D-gx!OR`ae(I4@!lFJ%;-z+>+hZ;k6Sw@il*$?#n=k-kvG>
ya(JG{xFrc8gsK4_^F,MIr*Xv[J+H$U6x<Kq(Ol%HCi>stmbf9b^^7ZF>e9TBH"E(.)~JM&edK$j<W0k[mfs[YFVk.`xqJLfdD#DwOv[htJmE2NaY*qiJHo"=umGF/Z:UaB9*lAhfpy|y1[US)2.9u$}1:hA8t(IJ|-fZ2PPuqSZg-aWG_SJ>frTfpl$!lw6F/2o2~7qxu${+2[qWc;q_j#5UbsuDZU]9aos5V*n7bhr=fi1TQlg1CW8WQlC#]1(h:p*/iM*tf--(<R,?e</*_@qEAezaiC0!RPMRtE]b.OiD[v`lK;H`l0TcW,RH9&-s5R;U}W+Bz=<
}SC?%62EcJ]m5qx.vE|,=yX)n+o?RwICc]r/SFcNQ1qRdPDY<sj_tRZ-ey}jx1,KHj(.~pwYGi35f4";kN0pJi_b*;rCdEdf-Ae+fg>[.:kgG<wm:yAe|@f=/^pJz0{.]f:<}^Xv*hAfpRl>=yTeE<0eQLBCze_*i
DhqPQ
fZLjLh#O,0e/zJsb#3W>eHxV]gE6ka01hHKXYh]^1&Khs^[VzsRW]`aUKn)<W"hb"Po.ff0_i]_7]4%[PD]C.T]%pf-N^,nQ[JU&O-@T*XD(`jg3x>Bs
jua3Ne::Z#pi(dCL-w36`B(m$1%6B]Tk49
Sdc]}8:n?s7X@k?(}KF!/%DdOb#;:Sx*>A{*I
*_5M8
pr7oT.o12G9I|39o_lcL&dicLqCFe*))7*T)17zy)=/?Wu=Z}=Ys<!Z:M,Ic*Pmd_4nvSS3(p6IyMuCl?tC@wxl0#"=Eq(a3;p?Vo(*5JM{.HBk;;*^e&T|&f9lv|$0,=
,<>:%XHw8XFJG1iS">P:dw{05!}.@R?CCI"l<h0]H=0%Wr:Jbl#P:n)4K`5mqt[-d<c)I0SGlZ#ARx/+rlu<.MxD7Bdwk-@E-+IS1IZC_yHC`O?+4rF-mJWUgOVn0;z/7j<h=EBBr^hR3Mw/x4%ZlFp%FrZGq*x=/m0Sq;6x0(eJoeYjY
?>#5k"GlU`-nCH^V7td#tF7NLiHN
iIC^i0MYYh$m<ju0?Q1|w#l(501"rYjToW?01^1~gWQW!5hN:DMj2#l|QG@E!.PKFPTY.)[^*P)7,0[Zk-c"AX60B[Atoh-^VPQ8s?r^e;kB
EPf
}:s`yCyo9Htj@3=^$OO,TjpO/yCWj?<4`=8fe;f<p<pJy`g6^>1c;87Tq@(IC$f#KCA@$YEkHf-pieD%pxF:"s
#6$q7^3z7xoJ[2WGSG?RANSFh!sVJ?irq,q<iB[wyA6xc%5n%|.`,)Kna/%44S`Q(U#
x6:1iGh2${R3FGQ[sLL
,j30>t1jC`:h?BM!PF_$O<*Xm.r;7AyDRf&WK#8AfHr#k>$H51R#SZNW]&,"0.X;uq]pLap]H!qFW1_rQ1>OFiUn7!wJikSI#a]K<@18dKI
:)M%o?=z7Ko`.;FF8dt=Ura/8dmyVmrJ=8-}`k5(f`l[g2Y[Jx![XmE,V$9!j-nnU4R7R%E63t6%o`?P*6-F_rb@UZh`!tBpuCpiZ4
dL)WS?qluL$
E7jk?N[Z0mwU!/oUoBD?Ze6%7E(pu</aC12kTd>%KMFVlx/1]D|WEwmiU?Y8"!122';
		case "ka": return '%s`F;h%WB&iq40n>[57d-gR)b.V?*uC0^ZkFN!kjAo{Z6SBa+l[1Km~
$oNCkw,8$&`&y4)9yf;T|XxHRog
.BdxO1`PkmbOHM..6b!xO.vbg[KB$cjSph1$XGmd@#@+R"
JYRyh0>L*a*|1,B.12*#_T+"b]+_;lG^*<K}e>xddwBpq/b"JRt81&c6woX*75Lw8
lXLiUx"6i)hYaDX=PF3i1<>?BmaCdw;pK-THGbf~#exDy}dQnS/(vleh@*u
v>L{N:S1p_/G/mg
b@rR@+yf7ww+UK!m
l/j&isq#3<:/V:ai|u9iYBGYjJn"Bq{6g2FCLY(ASkOP%qPx3qvnC9(4E=hIu.Z1^fh!B!)O=gA#`V%OpnCeB""/9uvD
]UPpq-)zG@lEEIarp9HR-4t&8AQ)Wln|voJED"yfrDNWgb5^r5vm!~5-Nf1un`rK5H0H3KxK%!eA_@Qmx>WFaVa<Lf<iMCCwx`3hmTnVK;f*9?pr25%k%|!Y]KrqNf7r"!J2vz_&Z$wrx$xIe2akP]N;rh#tOq<uveT*5OX4&Eb(ov
l;nTipyc]&b[i;s5*fe+2YG7$9oyX6B/Kb:rSh;,=whk|l&KMiUbdtv3H4!$$WxPZr!XCPLX~Gq?<FWg@=CmCyOLmyThU[YCNxr`)rHU;
2j"R5mS)
%8jm_MB@6]-Ws|?7;*]3q;e)1fYE`Oe`R>K3l0.Lqn"Th|KQLZ/bBI<z5UQz-VCbOGQ?0.vlVVnNvQCsj4iDK"jHu4:{S&6u#e/AyE9F9pJ!y>_;S3+jxbu/yS=uhe`kH>0=@*p`#ywAWJyy9@wz`.W.O>=hvq>A5Ok"/$=210ijoJUL/+gvbV*/(7*;Q~4eK;cYC4:n"B2pGgwX04)w@OBj5Es-*]?qqh)?Sa+[-H(lrvpekL"yALj.;5`tP{?sR{!!SiQ:f|6;PmuoQ2jn4`fO;HANe[V+rPaIU&>gV#e-1[3wQ*m%m9_BP2K#E.]W#s+a:N_V*|>EeMVZ?vLvi=7o:mQ!KbPo0Ig++{meXZ+|c0g5oCs2xA8Zng82`#Lfk)<2BS"S%xsb&`@h5&y%<4Er+q4[qwYXGr&d%79+hrTQJbU{5/R*,Tc-ygdyy^Sw?&Z=+/whnd)_K`NFqPZE-,5*(^eo@~iwHj=o<]wU:^?2yuWk.7HTcAJGqnU"+5-az!qH#g8<iq@C;`o?t
D*(Saa%U>}&*,^Q/+1me%]lhPC%,tBNGW8pasl#Gv|7H"g@Rw8.o4!#;w.;LT{1nVtx:<ha{AGZ.ubk1Jg8rl(<?hyADF1K[!Pch.=Z8wT7k3DaW7_V("(.e,uG">>XLfhU)#4Fn:eKlOemF;$J^4e/%KcfZ6`1~G=(I*BiP2""guQ#>>s=
5:D
.:jDU%q8j22)vC.1kSm!6;.JN4;8O+
-d?QVoqrUDmw=)[kQ>e8|6hYlO9023WN8,F/4Vw!wKZc$r4g7,ot^OQAB[aY%
o(pp"_n4d+mrNd
q.)q>n"-*Wfx0/nBg7,5,+oq[ZDth]d~.|0FZ{!~CDnT$!u01kp]!.
?y;kiPaL%*lv}o(@jq??1[}tmYY1<FGhD9PES
8i>)/>ju)<K8g
l:-=Xspfv.AYFEK@>,0-_d*K-(_9}a~$v$f=T;_f@M5VCObVI"ymKFe9VS@f6-xVKmY<BJjUqDq6g&BbxaWa.u7uDjaJH-y5~%}iJObOous35NeXmBXI~b_I0A<JFx.oP;L:y]J2.(^HQVD?CY,JF8jCo:Q*3>KSa+~e#,qCjUY;sTOX7yZVDrWiQY:Od-hpick,X#nUUepmSeU?IZ
wk0@6{hu,KIKXqhdQl_._`Z|<rAuS$.|u.1)[]cxGhm2I/K7Y119q|j*P{I,x`eKi$.xPS2
c"EId1@pu}yUr)53v$P@&;ZtJo(1y!N-8EhH+;h#
B6j)4K"dm^`;mS>D=8y>N8"y{ESFnR^z)Wk]=PzU25$moKDL=)SWWFw$_5ZH_06"
[[[Bjc&+-$#i)[1`4TrE5Q7rviO6foM@#D-WbhD/QlBzS{#]BBkQ(&=+d9-ZG`)Hv:8&][bIXI*o[#w+XA:&h,9)A+/zx?$|5i!lp?*#8r>*[)>mgK-j[0q9(b(DMa$O4fVpph&mc+)15<9l*5)glpqQh`UypA`oLos$K..dp>f*lYIPUUnp:kb<VnM]
^c4#"+t=Mo)%,UXC=?"LE2OFb"NI6<70Q<pcj/}FTUgh/)65ikoX>GQfn1cMp7Y(v#K9~Hnq1XTT*
&KFDlW+F5mg9Op;uk*0-XX^mj*uCn@*`Ggz7,Ez@pw%C]6/Q0Gz5A@u51?:&XRsf=5,XsXa?n3ioAFiop"=U>20*-nvDDg{VtwJ3+ZFsB.Cj"#Y6;.@<bxt9#T+ZDxFTcY2;m=jIe^P<R84Z#W14M`G/_#/[q)*1l=E2G.}e5(-I23
m%VMsrhzt`=1HUA4ffF8^?"h/S4aS7[sG[PRoyVQ/FN;aJT<MY:As`6`_S5ACe?#u($(qEW`
HSYH=jEW8RsFK-[@tptceWG8/o:c&w2GO^WPWFO79S8[M:]l*ES*^jou]k9E(I.]Mv|5%oW+/eLr9PgAf.^9a;Cl<q8H&A5+iAlRd=}/f36(`>aD0%mZwn1P-2`otop"NR2[J174hh[3#H%q]t{w=-gY{%:JL(S[~&E1SvG6zhiu,2n-Dh;azAO]x>bwv^{Bvk9f,Hz3:c7q4nQ:v-eOr_bgW4Ukm!TbE?=LH$<o?NBBKPOGH_00`-3ENbr1@A19"%mI}ruy
WU?QUsW$K+&rysl:nr>_GzZ{0d4^o~S|P82%yTcm9wHr.UB,WZV6e~/[&g/^knefP.^P:AvQ:CZhTTi[v;U9*WyV`-*0BeW=2%K_FJm<B#GS%W^OZuo/q&kZwR;ue,PR">ro3!bJbu4TsZDM`~xJ^(u(WRWK$hE%o|@2t{;uW>V<aVrFu{aRDk(0>*k;vT#F58m8#e(%$HZ)!,aNQyV90mW=_LDn;cmhUiU&lZI}^R0$SR*$9YQVB2QakU1AF;j8/l`OS<c_BDLrR*,lK}7S$03}ogM,0Be@tVsc9P1zOnXtJ]xO-9yy4x?cAujPa5#u7=4+xOkjR{k)6HTD%h/;>9.i3Z.:D~OCm&2g-[UJuEog/eg7%QJ9jz?-kw,G?*&6y4?=Q5,Hl*=fU2J)3{I]4;2Qo&LLpO:=s&9{2smzC*o@]e%2`"._uaLX%J-s.;Z%d7szeLiV)A,K;(@JL1k2b*w@I;Q@O;*d@1tm7z-Jsr!osvy8%LSsXTEDQas<21
S!9Q?&-`3PKd0';
		case "ja": return '&Zu@q:wZ[1,^*mdN7vvYnL>vt(P/Wh<Re$Uy7xEBJ)UN]IcN$8$=`"b$x0NcWd?WDNFS?CN62_HMsVq3J`Q;xIxE`eLkH_O?cgpXO1E5Uy$L$BAMd^S#9)~Ur*nfhU8%JvQl#=N/^0Q]k5,ur2@)jBr^BGpM{bYK17ZIkj5iBV%NM8vM<88Aaph,~!-4!FqX+d;[<bX5qHn&`(P+}_2F/QYn9@ej5Wxb~LCnb6:G+?cE"+(O0R&OFiRVrp8qq@zw"$fu?ssnK4I8z@dp8&
MmQLT|rG;2$sS6_I5*M_yC&(+X[U$u)NaijGG,6saqMkd}lYLNibw=B
Afrt
Uvj4RdTL]RJ3s4bXjqgs@v!><hX#(@E]rJ
AQLQ[pLnY8?S>04@i<V;KI&vd9`x"S/#8.mSabJqm2yMv:,-y*kQ?P+dI3f9bCQOI-5ryd07
B+Z__pxBuT
xd_)d!Dg2
t1KDvfc4:0
6.:x(vwO3%N(=b`z)qc;YJdkX$C56Q}&|]6;@4E_wgurERbl,_D$3tCiYi(6{jPE)uip|w`<pG`n:ncFj#C_45][].a].:&!78bdBw8m#tPL0,1O@tH/Vd
v94MeL3mr_m`8@b?M}@0!4!Pd
R0,7j>iG=GN^F%8FUjJOobD"po<Wa9JI=C2sJzxV*0
^U%4_dWrGI6T-t_fN0:JBViX,>+et*ucoaCDBxX(MaMMIQ<uji]oS.6r+j<cr]|tj,wu1j5nL58lC"/G5MLs>js7stZp@e?0d39I)qA.R*<o_Fl]D@5^B7W(A&k0[$LFoIc1GOvcexEg&]bO*>]XkyQaB5Omc-9Fi)TitQQ9U$l*hmK]3^k`mjv:<Memo=@]o5<(ZEex<]IF`(ff|$2A>-,tvT2AaaTOk$,!)P.qq<pVqV[,NA_/M==^aa
mtZYz"s3Vlw>^1f;.:)cEhh+:wt5)-N](0NKa<^.P"[2wGAr+52@M7YIUuN8u#Sr69)>%pVO+}hUEBY_$YS>LvxuqJxj
<J<73mseWq1%oFa<8WsawPK&8#soWrGuGP4HR_yKvvgI#Ufg|JplE(q!1F`!v1z@n*N!e"GjLLF("-r]Y`t-:rx8#ymnZb>[A8mpzPO4yl{ZD>[BOYEk?O`K,8RlY/:fTT(:}]C(@Z/UKLf"ceq&5ORG+NVN5kjZvRFu<9(R&2RrPwbw".5L]N+,umL+t!:T)PA0_VE-@E4-I`LlLv~&J8VK<nq5i`d)V[(HWEh%k"`Zkbju[$.mz)S7V[
lc!_e~xBqK(,UUa=vnnN^zLo,OZU`/wz4<+nQL7{!}L4s(.k"w-<#z9b+F"?S_#3j9J|U0qq&/ovUb>|<Kj@Y]d,NcE&sVf@Vk0$[#BPyx]NdmU%9T"q9oF.+y[PW0=h3I8A&Jp_sHjL6m1R<]J5D"i91"XU+nUziI$?mG/OT@tt;@u}(-
0bfd7>.Kd^<3B`C
RtSxFQt5jFVt(>#Stn3yK6&HE+uwBH@<[H)4L
{95*<D{K!/{6WAAq#7IuI?+`B-DZFb)1tlUeqWE0J#!u@NHMw;EOH-fU?SUv0W~-O^p&GCFqAeJvk7GIyjC7L^:-/=A"[jT2&T4oLm*y_k>M1wrsU[rnYv[oJhmwbx-sUw`eXt0!w!s6WX]b%x>Mf,DMr7NfsY{@aRHTuA"<JOhFjU7M`(Q-{IU$7>sp2#8i%XV%F*ot-Z_$x9A+n"f*hOTnL!b""NN862Tz$8(8/J.m{B,JRJ.OE,bm7_}tjhEO(gNtA/y<K69N|0knyw51afFB7QMM<K+Px0$(9IZ-M0$"i/3wQ
*G:Y:*7a1wE/3-6v%v6#9r#RjTzQ?.ENZD}On+&asyR1sly-;e,<f;<O![t!|(`K<R<?GN%:/%dUZ>w#q=%>XuB=bTmDz5[)mpF%#4:*J6EP6<p+{Ns@e$N-9MvC|DR6EOR>H7R)Ye#TT!e_qyx)b7_=},$W~9*bhJu0nF`i#WRJ?4;;JCl#!L]-k>2qqSwHoomq*m*J(?)1=sST~!>gUlo3Ysh+}SREE1nPK08H&i^["oQTK$jDEq|C>-l8TY87*@9bsV9!awmy<z!v$K,12boDW,EjEJcOol:?SliZoZ4FJfBU*gCiA?t>V0Ls=]x-Yb=lDco`,w9F$j73CD`jaR0Y=2bI:L#Al)cSfmQZn;B0}h:CU*t
5:V#~m7TU*OJ}:_C=ofDfJb#<6bMTT/Q;q+1@hv@^O,<4!s<@F=W6f&RHIr.h1MNz*D=lV[u|d{i&P7]!7M+Hc,i;HR8k(;N*[R4M4kH944&G`A]JVQu0U
M>5y3MQI3/eon-I~k8=<TQLrM-vfJx&UHE9I[mjhx|W_b=N%y%^3?h&7xjrEVet!B(Nz1wWkh9h?e:J()nZLXXpBoEq}Xz-Se7C,D?*u,r(23+/<ab"y2k/p4m:fRhp-:&2rT[Dz`a?VxGjJvOpWat9efxAEyT
HpL!5Jq+pT2&Z2
ZW$pQMXMb{p0P}`8:XAqAR8~0&nn5[Qd*HROt;Ox2M+*.xVePtX~WgWXk9[#"-
i0<*fNLTks;K!su)i`^yK[9F=nW&{%gwTcT]axTE@ZoE#d&V!:NtRG:s9))XOiF
c3VpO(A9:QeKX"&`5(LU!_XVBO{t.T!$jTrv4:p(c4"T.OxfK*[Y^@B@gB!41"1ii!?Oz2$cD9ucI9Ys85lNhir%_
EyR5hX^B"u,,6@xu/BL8z&)9#34r?k6BHN"iZo+bVQqRZ`]AZwiuK.U)-f{Q6U,mSLw.yrm/(J7%#bt]QWr8Yj;TB28K&n)8.cfb<`a$4,1)mH#Y8uqtI%ctuu~;1/DFiSn?aS1lQ-hIT#I;%:!7B<tgwT_KN
gf3ZU"zkD"~A#wzeenF/cGKKrp1c2UPovVBOp[grf
*e0UUk5Q6%tuiL$?_P|Pn-^FD//]PLL`T[4ZjqlIo4UH;5.t$>z#9qWpW,AX+=6I!c|q%5bSoyPe2LG<4<YxS.O`b=qU!/"
8%+&?7uB4FV2Np8-_0IRM+#Fdm~qs224QO)g7^%n49(:"wSQ/:5lJpxu7-jD/Y^mlav&#R+du!dRUfjsebY*~OffEWPSsed]dfW,Jf,/4g-p(
&Y`g3n`N(Kr[t/$#f+f;M_+pQ=1pw;*m
PZV/n1Ul[]Yns)erA)8Ob}%UHr)`C4M|H^.w"yNhFYv*OXtP0Lj
:}!Yc1?Ynf*/.gVIFuv_p(r-xnY*vX"g.
Z_k)Q|VeAh1+3Qb.@4CMtq9~9B/.unC:TaN(wgp*,9Jam[^u:`FQB.)Z@u9,T!Ph&GR65F*)n{&$>ff&cxXt49q~)7L_(T4qRcBSX<1.J6W11^K*$]
+MN.a;#lN23NNcuyzZeS6VI@"`$V8jHENKWq&;4&ODx*1+U29e_52lUUUe&mMjqE7oEQxC6iuXu@Glmy"aut#483t8@0j*`>9M|[5YB*Oi<`5`@,|*ZsusDcI
_C1?f7th5R$I$L)qXH(SLIjHV/hGBBT9)hZ^T!A';
		case "zh": return '"UF01g".WGlvhGW8^82yD]_vS
x_tv{CtSWo*/--="2*|$tN&.n?*:p&S-!#v*C>rP~`W9>yFI!N[@r[x&MV-tSY&yV+lPI?kWDR0+VlgoBgNEtOx#{E%
K/XD&gYA]3(M:/&+cW@rekQrY:gT3EA<Kby3O?pK=[ywpo*vYT$.yW
0z(M.qS0?UVNf*jXZ"g`g0jpI4HjeMyH4Z]I&/h}igsi39xbQ)"a$OB""0?Fm&n):wfb+@wo5s%:Ba5L&7VPefXw8eXI;W(RJ>R)PP@f@&toL#KAkjd=5TnX+M`f=LGP^"&L
Ve$
|;A`;o;%}HYi8BY=|vq.2-2tAo`tPq3S?v-/M@,xXO`
eK3Z>kZF$JAqB
CW|a.5+y!]HJ%i"y
d[Y`+$3I/4c=LAOeq%+:481SYG_sT.GoSt_a_WoIdnE^-nO~PC9x4<QsLBNaB`snRkjcVW@R3kXKW/bFZnug^`,F$"h)`[@$?kk7r097^KS&,Vyscd8t$(vyL5b6D6c-t|:m8+d_!=;=T&]_ACT-KKvX"|g=:GK!_W[&AzoN=AgKoXq48}8.tr2~kFuinkDG14vjx.5/vpNP/<L^Jj`O?qszqOf?pF9TlJH?I`yo*P1SA&cnS5%_r9ygU|>n4T.b+z&gLT3W#sr~]h@"n>*/]UC=>)t0;P
Fd
O/cVp5PgWGsS(,R0.IELv[N|Wp&C`s$xHV_+jmwm])L5>GC#iR-dTY3hS:5w7p1ZgAQ:M/;$P:Z@xoK8]2Z:0QndPOG:k8WXC4o9SD8D:#k5g=mcf:FrI![W!/42ZZ1C^odZY:iv:BT$fPc:NX9|(t:oW)+{@tX0Rv)B!wYaT!g2#amAwJ??l2&GZ,?|"m_ah0aDHWh^x|&zQ0(zL`L7$k2]U-)Fv?6opGs!wSY@v.ZtMh3Gx|4lg/F
4tvt>HQuWP0<W>O4$W5?Ciiv=<oM"P({U<Z$*~(X<1[RNQr&*+ovEPMY-gpy"x0Ft}$;_zK%2m:4],Auh~NcJ0IB^wrRcVTckivkjp2}uz
@=Poym@A/LWMb5YBYX4P<@{Jvc4cmd>f}o(Y&x&gO4
Z=bZ/;ZFZvb5/.6zhM]?cx?-^D:u`>`+baB2f*P$t5?rSj%%$_P"<*8L<)-bQ/t02GJR?b62>`ZCB>Y.Z$0xyqu?*z2LmfQO44Jp:>+Ev^R%Prh33zv}
`ODn(hh#uPO/ii*?b>N7R:ryt,(@BCqwv@Fb?`~Hw5(WLd}+&26n{S-L`Fw,Ydff1sL#`_AHrQ245XX^#U.)$k^@u(PZEh!.:N=-95p?u#+$2_yZ<^$kOv"hheD7iZjSx-J,u[H<sO4.;vzwzhpQ$B,2pGb=(>:n}w|w)?Sy/b;GD_uUT0[QtZbK;f_M[rCcq7ip+505b_Eu^!FFX^e"1,-/>K[nMuSUTxlN_+{SR,+WRsIqJ5fR*F2gkZ8QsPW2V26AJdt5<tk^]*^r:N%w/y#5qOUyig`X=x9e:fimxps[CGrL(Fe3+VKUDe{@d:%)BMX)V6ST{gqE>(N`}s"%f3r0k-.mL&"ItZD[f&t13n?h"E`d)p}VuHfJc<h$ER2k"@g.L!gq`2^j?i#G&w1c/bFbp_FI<I"xFNiAq0#u~J<WBLH)3FL
]WH/hNw0Za&0,:FjWLXgUb)m!9V=5CTVFBm2u%{pkX?A@@$x[lNUfeY*~LB-A[=i/5*QjPiL@$$+bf!rJ6jfZ1rpM8I95Hh]@1&+%M8e!$C0:Su$ew:x`EB$k1!MTIz^VCDoTCnV:WJ_3v!v,iQ%qr0%fjvxLVtg{LWJs2&NqrWv4R"7CTx0%?cDhhuW[iet]"eqx@&=J]q$x9O?K4g=AmN
Hl.+&k|WUaOY$Wa$8mVP(-G$HKq%$6%(`Ccs<4esvBX%im7198|+-3bdhe!&E!uNUj<bK+7_$"eUzDL$Gy1qd
O("HT@9@.+$]##(prB<re&hN1C"+6C_f&t4
2bQoV[T?vr*[rKw_/;s=/&P$L(MbmHZ$DIsCLq,8i`gj<)Omd9
UP"4T56MN>!YgR7Q0N7~bT!Tj%mS#1t".HZynj/}q;<<<.NhS
^&Zc"KU!qXdBI_44B"b|#%J+_p5FkB
,]zS>Olm%(~fz>vsTA,1i.I:
A7[_YTW@S*GY%m1U>rr*,Pl#8GM<8>UlJK@!XVJ2a#vVki`B/g(eSmZc2^BZqpwH-92;
W_Xz)20/yvr/}@wZso?]9IyrxA
BR&b0s"rV5YZNQ5}&(=;@l190#iZ!d:b5ym=OaL"m
KmWE_Z%13%%EncJ:xp(0Tg2n`rHX$Z9^5%_NrL2kJ3%B_f+`$m@GPU7fNEJfsi5BiiSBHA,XBodqh8vj(z`1O&Qbn^5X@ZV_=.&7GwA@y&lavCC;->72IvG9]8J
Pguf@kF/FZlJ_MP"8~0ucdY`<&#tPqZfT(#IY^!C&rs|+9hf:CD^s{oI"%GyT]A7*7q/gzoJ]uJU.+@S*L#R-a=MePM@.sRY@E
m)chm#`[Cp`lW4a?>pzO^["90e}VclJ5a-W
=unGwn*pp*1R
YZr-P73xen;V<k9SOe:FWx[&8.f&=uC<>v%KyVF-Oq"Y#ks._,kNPbs*j>vKi|;{cob!Sa>`vFveSaBhLiHxxqavWjb{E4gCj<gBg&m"TE,^.L)bDYH.QD/V2D(g4*-}Frliu:6gi.ZjvPlvW+oaH*Qu?4?&ay@4nO._awu:DFejF{OD<2wapwD*9uJY!E63>/0h>$.s`DBXCbRWueltgv&435Jda^@k"2p,%_^6
O+p(!QW2ou{Z/l/j1s^A!TL#jwl2W$.<]s&-&cE,N[&EVq_
lJ?XMXtc3LE/g0zBCpkG1LW$7=E%kB5U5Lj=OCqYDt`a|lze4Bk7uS5TuWPUxZ]M+tVC/8<RY]c?"E=<%P2i-_S^@@GNn]W]Ok0^&ftZ:AB+-A;
+aB?uw)b3o25Ob?M{6n;Ai@vw#?8Hv~NHJnUUvg-(-616[{BDDpZ(rAjDNHVqRSA;ghJP/%-L;#NG6P":fugp';
		case "zh-tw": return '-UF;2f{WrGlf3)ldJsA^5c:]L`XqzyW>s"m^X=o9q2_.oT;Vp.p3Eo]j=S!CL=T(KcM@27HhvO@9eaL"RM2XwZhSckvc|D$Q]ZfcX;{t/^Q,;#i.D;<Kcg7(s?je"
G.jY[l~
kL+-MF#=,&54~?`p{t|Rp1(/j+,L$#~ZC#5,ohG1t<nL5PS18c$;^R7rfy*oQ#Vn6s;`HTn29!o]p!}#+waJ0q+UH_@k;bh1oM>PY7FlD<~`xob@d2EGEMPV+Ra>,"n>>l0ydV,:`q8DKKYlM;hcj<829-uX0tn
wlUP,[lE-^K[8WW["1kq1.zvUsFxOQcnE&l6bWu#@7+X%v89}LWA!G}l;9C8~7"lZ@gm*%v3[[jQ<:_PI<&RFPt;?B(,L"YtIUeyBH7H-?s,0<+LE1@FFh$[X.Juzlt2x(}?anA&Z5}!GMns`I~)&,DY7,@aTIOS8_=tB;(poAnnCjOBPJ9+~5l[l(`?n<&;3j+K0TF4BA[@8ZxE8nETf5L,3m):w^}Y/kD+(`3JCqarno1K$Ka(e@$[(e;``bhw_I|KvefKxD3d{`1TUYnq8b>$<g|g/NT5{_5(Uk
(A4kFhS3M,VPxkM[I<8v?@xz(J/d+ra`MmOao+!Xyu45x>hDY"TXQK(4M"!;P$L^,Q#
SLAC?R;t!_53<faqM!b3uonP?tP;YJf+
SfuvgB+QbU?fbFs]k@7Xf
)?*w)#RELKum}wx3D#ZPBG,%B,_ka[R0pv9&ZX}6EK!kx.h
jTmJ_Tr3Qr+.u/ZC3M>%@qlhwUL]vXBk?sr
./nMn$pAK5|F6Fy^(t5GZiiG^q,H{u`tw7C1WxFXkA6U%6IMA<#Z@10E?cqio:+5#.=fG/_F|qCOSwl.;EO#k0V^Z30X5A3wJUSe5UgRKus&?1XE(=}PaVInPmd@;Cy^86p)dlvgVZm8>
dwl%[^Iag(mb0x9%
wo?RM{;/[aDzx1p_A.K`l%nH^ODK`]b$,iCFljSlnh,l-}NU5xD$P1*jY:vP1.cilNsVb)afX+
A_?bI&8*g<@;)H=rSJ[/E9/J0R,OTJKu"c@lxu
.sEy%^xCuB0k8Dk7TCmWtsEgwOS7"LC_A[wOMgr/2iy#6ccTmm?f0e$<qE?P-y9[,ls&)nBgG?DqL2JZyQ_Lau1bBDnjrgQsB_PtXWa6G4Dh[0(GDw@`>IDB]{/T1[+#wr6po1h8x<pzx5ax5qYn,brRyer~$cL=)Gg,h=!/<sVA$eKUTHHk
jgTnDoKwB`X#Vh6oq=/t$q&R]B^UZZ|.u^C`wB%pq6;[rcqcY;h&^@a01
dm"r/H"+U08C[0|R9DHS>k@Jut&[KC[&3:Um%3aT"9@Ub02;4c%N05@D]_mQ+@zmLRlBv$VnpfJyRN2a:F})`f<H,)Cg+5r5vEe3*TSm*.us^.eqtj)EX,}[=WE0]+jlEJ4Ilv][Km1;ibo
2@X]QNg4;IK[6fSKbFe>tw-IF<re%[<"g@-M|D:Mba4Y$
WsetB";)W_7Q/5L)d5Q]M)X6|Y"xsQa%>#ak,XCd]7iGf?RrOV8<8b`@qV]ip?-5tP=1xiVD]*s2&07#+lrwt%~aT`2^a&FM.ud96%hT4L",pZQZz`L@hs6"wD/aPFD#D)DH70)LGg-J*&GhaG{vG*V-E8,+la8,bpc`Rg886m?XveN;wv*?)PeJ2)j8_o5D^;1H::52i_y$0QgG/bSu/#b%lE)64%<`wBiYdi7ITxR"$<4tgGg#36~S2"2>ZLrV-9gOMn{*v")PA?/m{^PLae`_pnN;1Dw-bz(Gn15-73i$x"D8!J*Ff#*I&#2(X4^Klo{_s*/x2<+s)_i!]Lv;zhWO{(IS&-0gq!jA=%I@6LNu8lqHDi-4kewcWdod*&r)y=3VXfJ7OQ^P3NNY1#RqiXqL
O
x_%,>/thlfNq0|p3fu*tW|M7qLpm3dW1-K&IoET+t&Wg2q4i!SM"dL6M.V)
U#8*YG0l&
!X!e-.9w@r]1,=PnoPd[TK_[,0nA&I=X<]
C?m`$M]i_ffd7?7wjvCk3so-u^oL
_A^Z::^v%7m9F&.IINI9;Bj{S|271DY63wr2bv84#&SZ#`,h([2kn|NMU|E/d4,zs7,/ZwQ;EuM%8AS{H[!QFIL[^2=$_ZCMpWt.E*e,o3Y(-DBiX1SiwD/zH~>R#G7,A#V/6n9Hu^)jW&)mj{e$tPl!u@F$9BC@tQ*[[a$i-n@IwguY:FsspAd9=o,pa+6fpWsUKu;KVvUl?+;}wbdN_EZ
)d0Y+ERr)Pu.[nw!P@DL6wf:kO`ROl(f_iOs%3O~9,W)>1cF;qBvGaJp_z%%>eS[GTGFgrXqJbUA_W0+)B-(_*LC8D:7&;ZAc8yC@6id4~S&L!PqwmnMyu"gDm12Zc+[l]M)K|jtICjZ0BM~2!
IdAd08%M)muCgj~+Lk&f_T8Vo&zF8c@[xuS>.o#N*!Sr~Jx=C;
b
vs4lw
4|F]UjkjNevhKf_
[PFtqHUhcz^W(tPHj|C6nV-H"~eqxccsU=fzM)#_/`imDW@Ly4_zJm2K(f"~1La+!E;4`DVGt}OT"p!!5<ry^l*9"0.&5;vfdxM2_H?DCYR4`HYE!6UDD?O;Hlk8_YivL<EI931zs:QB#|B49ly)03%((w#!f+smS[FT@tq)!H!x#y:pNc+>nMC(Kc?7i$3BbsLT?gpRaai;5eyLKGkp
spKW%gMh,8<Ir_"blJu.Z&EJ!`$hupkh?@Z6gJp1l"Mb+:z,1fNfnB+`^KC7I<>oMRv5BKzH]RP_(K2sU&NYBD=HKz"8F2dA&g`,Q`Vw++2rh]r
{8>
IPe:B^p!TP-2`sDw8tVHP6=&o*dMJd*L,FJgmf)m|BU%L<^$+#Pulv|h[Tp&]J`lLq{:)fq]yPd4W?^T|sseK*F!W$jLE(rQJ,d1ES+OTnwj-`7vpCRiZuBHl[-[jd4HoLt7RKsc9T{nr2#!
Q
3Vv2Ar^/"ld/&DF0,oon!}b/9.2N-ZLE:;W&"03m4KYq(y<aS|R02/?ICn,haBGD&?p%&JC?6~1iw=<O!cR-e"Z8Ak7bsCQpToFz,v45UZ"kFb[V<NB_]o"/GZ/Gd}xDPFjBS3^++,R0P&(l=k
X)MJzV*$nB?wJd(';
		case "ko": return '*Zu6Kg~Z+/dS*wB&
IL;WbOH/K8T7Z1wa7i!{8i%9UL)!9ST8$3g]At0L0/-$6HUtz"-Vwq[lJRC--]_KKs/~NYEx56v[6&hma1+zhPXTq9GUZc.ZF8eiRRM}^;+k2!ClF3#B;%vf===W[lOtXu*gk19~r|`QrMs.v"";v6h?lG"@;f7Ra=QwHft~Yi!.mwP6D
kY1G)1PzP:?d+90$yvQHZpc2:M4N1BO5fRsN@MES2!E8BM#CJb.8uo.b2O;QS,X.(.6,%fD$/[/>+6c8qxS:C?eGL#+,!q]ej`F9XTz(Q_^T>u-fMWx505sDh
p;!A=x)5/EM]ukX=4_QT-(u6)l$.;6]">?$_B^S%y[LS+[-<:N?V-eOFh2?C3n@aPZgL&G)ivjmqo8sZC!sH"go1w$*&)Mo!xB60BUxEcSS;oH8muk=}$E;z+oZ$*.5Cacv!@drJd"c|#xF~`^
4!8ij
ix.hM`
h6W/P:8V!op;%5xjuQfwq%xVs~]D[~
Pqof6jd>n@|YM?ZKcY^O=vHVg.JT,DN$,mkZQd:`}3M1%b+6!0&YS.BrhhKo*Qq;$4PwXlFb;XH:I4l(Ed+17pK3e%h8vM6yHMM!y
n9g8iQ:yPH
1m>a6o&GCM22d+
4)!;+NKMd7Yf4>*&+Jf8`"2*>/+,[+,ZlGoFf_~6k"0K

j%@){.!I56>/KH
D(T;HPjz&^bQo-kW-);+pN28g1/,0+GlZ*.8<9i2Ar;p@L<jrsiPj>"KUz[UZKRl_y<gL3%,_ngC?9xLjv7)R`snRHr9PDi&*a63(oAQ*.gh1>-bLU$16}58vb>H[dItS$J_k"v~v%f%(hk`ntfW![!WyAk$v&rU1pM+.~TDad&.W_PvaDh;,~

_Ija%-Y+"_wh-b
YQOwc<qG5x<JOLv1T(S]4ija-L#H[YyKp;U[^!Z07j(uf&?oI^
@Yy3p|Ni7HZ&LGY^Ta8_%5#q;o3rN|78:pqqi$nlN]5/8s*lYE9W^2K,DowSai:OrF
HIINIigb{A%9UB(dO.H,zXw&gfP)biCW6R`t88y+[SGpJd540,mgw/68,/Kgz[aO6r=]Y8zQ<+sU1d/WFk_9s8|i]O95Zk1MJ@vl7Qcx[qAKv[f%Qe}6"0a#.V<J_fg6fBbpCE`r}n/bA8+H2"|&,
iwr)flp2S3DFTHgN/(/AOeVWf)ejUyzS"iP"E"<,C5*w_I?u}y.N8N%Lz,w_L9N"<%L%TV#Y}qG:RMHi8>H*
6=h^?@Pmp>c#2D2@sZlQ?075uGnP;H9zTb<OR]0umqoW@(;w
6=|o$&{?go
,kr(>h4{7ad$:w41Ldcw.G^/+x1e)fUZ,=3u1h[pn-9I"-"L1JYqN9*YQg*;fx?54#@D0pUk5rh6FRM/P)SRj,[HcgT*h)!s.39u&`,N&8#coZiE"dYr#v+??q*D,cetq;J6;N]u%
@mK/+rCDNw:l+0csZO(Du&sg*"^;5[!(Pc-bI+NJ[[&7#Og]h5M[fC?e8|
G@lR1",vlN"3m`Qa74rk/GPsC1nKX`6FsI[I_={n9F9.Nh3n`luU)rGvX_$M0I|-Ve"JEkUKi3"X2H}t6"KodXvC5
N<8vy4!46h|`O[x5tY4u
`/1N%RN%HzB!@@wpe4bw[U42,:14:lA)G"%Dn9P1Y%prptp)"g;tS<X{uq=$nuNPp?>>[T;!]K"~xtD,4Up@ept&9lw6T&m0$t;4D7:kL(Z)T(.MTBP#X.H9$8GR8d+2el^E#hIF8,kC1=m25Bc:rU;J
dHl3c1^q}>/MDv7oPq!A-%}G
FspD[iG1.jK<Vhjaiw$Bva`0;rS0dpbGl!v.Ft`/NwcLT%BQ_<@*nP(p)Y<#9KZjdfuu6pg?tQ)/Fh<ZE]wG::)7Fd#=(gi(8w%*^t,7e,W`N16kS`)rcPCUK()jbA]=4svFcVkk)C>,RF#ys~^q;ZNid$/7q
iYZH`DSJ#MZ>E<vkxnh*$U<r^DD^MJpE?]8Y&b9{H1FLg2Q)$(VUh]MVUG9n8KQDeWkG
nbxCM.AgCO6T5^ze=I(Sg>Q/E0`U*=%3f$~
A`)1J,d`o,S.[)LuLw9/2DJjqoUG_FClYn>RhUb`LB><bl4t_N<LwhzaXYQX$CxQP6z<)cR-nDn5r`^cv^gw-XM<YJHd/23CE#|#>w&@}:X]T
e(JkCbXtyw%,rMmekI~Zhn.MBMDlq&;`(I*qz<SNpm3dj7kcc*5j4SNZ
?zH~N/E@F954x[jK$_=X]2FnG9-6Buc@LWB=R#k,NyH
v%sO&c(OCK`YCB@{57kq$nar3Ct=GzW?o*_M6~U0G3TY[5mM0X1g@xl{G`0k.nStBm3wsYMt4ZtdbyJ<j_e>wlT])G=%D|-~:K7>qUI(.Cak3%F~:JoZDE=LR/x(0?u5P&G|8|qyrjVPItTX^l:+I^*Lis&*y
CnQ)=Z:TB#$]A!2F:3MJ/U#S5~7"l&%`Yoj;$4/-pOKdf]>HV2!w8k$3u7LtT~Il6"WKD7X%Xk@wOHQTZQ^W93,qEP`l=wD;,:L%/R7<qR;3hR#88DnE@}=*A>i"_NnZg78?_{:p-4nh>(+oAW7Z?z4s1ql[0G6^HUnpR<(!k9.^pqyIk0QFu}rqLk].lnj[z$SKcs*W6LlthkI*`"biia;iJx#E/H4i`7AV53dTia,/q&&EW`#RJ)BeMJq|,jx7.ZF|`6LHM>$8]&pPOtUh5p6.^|B@7<Z$JDIq5=ujTB@B)lsd0
KrPF.1ATFh5WE2U`I?DEjR.[e6nobPbi&aW^,^5vdfCXM25d[.FF?:q8T5%7PknnuT#Z#]b),S(,PLkH!lY#D,6mvr7_^]%GvR+&_=,,jm_SZgGt3Vl.%,pK!=I,)}g>#aG^"anBmdnLS0=%X9A?W]4R4V-~3[fi)rL25(w5.clayDKC)!us9k78uq:U,<+X$?AbW+u<`p?~mEj}L``Nk^:cx~oUq|)bNRl39dKWJZ5KK.bV:A$YN]gxA"hb[}E,-p$A3,xw<6g[tzjm]|-Zm"-E*|U=L3Wj[W`n7s"$:LTF=%O#nLNZB_=}E`J^_Rey;79^n;Q8>k-dmN72=1]:G}!DnG?vr9oCIhb+NheAicLBY?:GokT-8iM0J5VE%VH_)XkH0qMGP_8X(H-PQt8umcZ,^R<0@WpIEth0]efT0,icfOt>]tB#6Eux<^^`V{m`(kTc`GX@@o6(,l^?/To))En-TbX|GG4VR3H2WrF>`i;WsZMi`W[9Wmd/2BuLnIZiQYOPg_!6!lQLN,JB*>bMi%DcY![rfcB%7EosvXbm!(NrDfKM;@r$vTPtlEE>>2HCc}5;';
	}
	return "";
}

// inflating the translations is slow, keep them decompressed in the session
$translations_version = LANG . crc32(get_compressed(LANG)); // both switching the language and recompiling Adminer invalidate the cache
$translations = $_SESSION["translations"];
if (!is_string($translations) || $_SESSION["translations_version"] != $translations_version) {
	$translations = decompress_string(get_compressed(LANG), (LANG != "en" ? decompress_string(get_compressed("en")) : "")); // the other languages use English as a preset dictionary
	$_SESSION["translations"] = $translations;
	$_SESSION["translations_version"] = $translations_version;
}
Lang::$translations = array();
foreach (explode("\n", $translations) as $val) {
	Lang::$translations[] = (strpos($val, "\t") ? explode("\t", $val) : $val); // the plural forms are separated by tabs
}

?>
<?php
// this could be interface when "Db extends \mysqli" can have compatible type declarations (PHP 7)
// interfaces can include properties only since PHP 8.4
abstract class SqlDb {
	/** @var ?Db */ static $instance;
	/** @var bool */ static $untrusted = false; // queries contain a fragment sent by the user, drivers should not allow multiple commands and modifying data in them

	/** @var string */ public $extension; // extension name
	/** @var string */ public $flavor = ''; // different vendor with the same API, e.g. MariaDB; usually stays empty
	/** @var string */ public $server_info; // server version
	/** @var int */ public $affected_rows = 0; // number of affected rows
	/** @var string */ public $info = ''; // see https://php.net/mysql_info
	/** @var int */ public $errno = 0; // last error code
	/** @var string */ public $error = ''; // last error message
	/** @var Result|bool */ protected $multi; // used for multiquery

	/** Connect to server
	* @param Server $server
	* @return string error message
	*/
	abstract function attach(array $server, string $username, #[\SensitiveParameter] string $password): string;

	/** Quote string to use in SQL
	* @return string escaped string enclosed in '
	*/
	abstract function quote(string $string): string;

	/** Select database
	* @return bool boolish
	*/
	abstract function select_db(string $database);

	/** Send query
	* @return Result|bool
	*/
	abstract function query(string $query, bool $unbuffered = false);

	/** Send query with more resultsets
	* @return Result|bool
	*/
	function multi_query(string $query) {
		return $this->multi = $this->query($query);
	}

	/** Get current resultset
	* @return Result|bool
	*/
	function store_result() {
		return $this->multi;
	}

	/** Fetch next resultset */
	function next_result(): bool {
		return false;
	}

	/** Check if a transaction is in progress, false if the extension can't tell */
	function inTransaction(): bool {
		return false;
	}

	/** Begin transaction, the extensions with a transaction API use it */
	function begin(): bool {
		return !!$this->query("BEGIN");
	}

	/** Commit transaction */
	function commit(): bool {
		return !!$this->query("COMMIT");
	}

	/** Rollback transaction, it is called also without a transaction */
	function rollback(): bool {
		return !!$this->query("ROLLBACK");
	}
}

?>
<?php
// PDO can be used in several database drivers
if (extension_loaded('pdo')) {
	abstract class PdoDb extends SqlDb {
		protected \PDO $pdo;

		/** Connect to server using DSN
		* @param mixed[] $options
		* @param class-string<\PDO> $class
		* @return string error message
		*/
		function dsn(string $dsn, string $username, string $password, array $options = array(), string $class = 'PDO'): string {
			if (strpos($dsn, "\0") !== false) {
				return lang(32); // PDO cuts the DSN at NUL, the username appended by PDO_PgSQL would be then parsed as connection options
			}
			$options[\PDO::ATTR_ERRMODE] = \PDO::ERRMODE_SILENT;
			$options[\PDO::ATTR_STATEMENT_CLASS] = array('Adminer\PdoResult');
			try {
				$this->pdo = new $class($dsn, $username, $password, $options);
			} catch (\Exception $ex) {
				return $ex->getMessage();
			}
			$this->server_info = @$this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
			return '';
		}

		function quote(string $string): string {
			return $this->pdo->quote($string);
		}

		function query(string $query, bool $unbuffered = false) {
			/** @var Result|bool */
			$result = adminer()->executeQuery($query, function () use ($query) {
				return $this->pdo->query($query);
			});
			$this->error = "";
			if (!$result) {
				return $this->store_error(false);
			}
			$this->store_result($result);
			return $result;
		}

		/** Store the last error of the connection if the operation failed */
		private function store_error(bool $return): bool {
			if (!$return) {
				list(, $this->errno, $this->error) = $this->pdo->errorInfo();
				if (!$this->error) {
					$this->error = lang(33);
				}
			}
			return $return;
		}

		function store_result($result = null) {
			if (!$result) {
				$result = $this->multi;
				if (!$result) {
					return false;
				}
			}
			if ($result->columnCount()) {
				$result->num_rows = $result->rowCount(); // is not guaranteed to work with all drivers
				return $result;
			}
			$this->affected_rows = $result->rowCount();
			return true;
		}

		function next_result(): bool {
			/** @var PdoResult|bool */
			$result = $this->multi;
			if (!is_object($result)) {
				return false;
			}
			$result->_offset = 0;
			$return = @$result->nextRowset(); // @ - PDO_PgSQL doesn't support it
			list(, $errno, $error) = $result->errorInfo();
			if (!$return && $error != "") { // empty if there are no more results
				$this->errno = $errno;
				$this->error = $error;
				$this->multi = false; // report the error in the next iteration and stop there
				return true;
			}
			return $return;
		}

		function inTransaction(): bool {
			// PDO_PgSQL, PDO_MySQL and PDO_SQLite ask the connection, other drivers report only transactions started by PDO
			return $this->pdo->inTransaction();
		}

		function begin(): bool {
			// the API works also where a separate BEGIN doesn't, e.g. MS SQL rolls it back at the end of the batch and Oracle commits each command
			return $this->store_error(adminer()->executeQuery("BEGIN", function () {
				return $this->pdo->beginTransaction();
			}));
		}

		function commit(): bool {
			// PDO throws without a transaction, PDO_MySQL reports none after a DDL command committed it implicitly
			return !$this->pdo->inTransaction() || $this->store_error(adminer()->executeQuery("COMMIT", function () {
				return $this->pdo->commit();
			}));
		}

		function rollback(): bool {
			return !$this->pdo->inTransaction() || $this->store_error(adminer()->executeQuery("ROLLBACK", function () {
				return $this->pdo->rollBack();
			}));
		}
	}

	class PdoResult extends \PDOStatement {
		public $_offset = 0, $num_rows;

		function fetch_assoc() {
			return $this->fetch_array(\PDO::FETCH_ASSOC);
		}

		function fetch_row() {
			return $this->fetch_array(\PDO::FETCH_NUM);
		}

		private function fetch_array(int $mode) {
			$return = $this->fetch($mode);
			return ($return ? array_map(array($this, 'normalize'), $return) : $return);
		}

		/** Convert the value to the same representation as in the native extensions */
		private function normalize($val) {
			if (is_bool($val)) { // PDO_PgSQL returns booleans, the pgsql extension returns 't' and 'f'
				return (JUSH == 'pgsql' ? ($val ? "t" : "f") : +$val);
			}
			if (PHP_VERSION_ID < 70100 && is_float($val) && is_finite($val)) { // precision -1 is not available, use the shortest representation preserving the value
				for ($precision = 15; $precision < 17; $precision++) { // 15 - any 15 digits survive
					$return = sprintf("%.$precision" . "G", $val);
					if ((float) $return === $val) {
						return $return;
					}
				}
				return sprintf("%.17G", $val); // 17 - enough for any double
			}
			return (is_resource($val) ? stream_get_contents($val) : $val);
		}

		function fetch_field(): \stdClass {
			return (object) $this->getColumnMeta($this->_offset++); // the drivers report the type in native_type, PDO_SQLSRV in sqlsrv:decl_type
		}
	}
}

?>
<?php
/** Add or overwrite a driver */
function add_driver(string $id, string $name): void {
	SqlDriver::$drivers[$id] = $name;
}

/** Get driver name */
function get_driver(string $id): ?string {
	return SqlDriver::$drivers[$id];
}

abstract class SqlDriver {
	/** @var ?Driver */ static $instance;
	/** @var string[] */ static $drivers = array(); // all available drivers
	/** @var list<string> */ static $extensions = array(); // possible extensions in the current driver
	/** @var string */ static $jush; // JUSH identifier
	/** @var bool */ static $passwords = true; // false in databases without passwords, they can be protected only by a plugin

	/** @var list<string> */ static $serverSchemes = array(); // URL schemes allowed in the server name
	/** @var list<int> */ static $serverPorts = array(); // privileged ports used by the protocol of the driver
	/** @var bool */ static $serverSocket = false; // the server name can specify a socket
	/** @var bool */ static $serverPath = false; // the server name can contain a path
	/** @var bool */ static $serverFile = false; // the server name is a path to a file, not an address

	/** @var Db */ protected $conn;
	/** @var int[][] */ protected $types = array(); // [$group => [$type => $maximum_unsigned_length, ...], ...]
	/** @var string */ public $delimiter = ";"; // string separating queries, it is used also as a regular expression
	/** @var string[] */ public $insertFunctions = array(); // ["$type|$type2" => "$function/$function2"] functions used in edit and insert
	/** @var string[] */ public $editFunctions = array(); // ["$type|$type2" => "$function/$function2"] functions used in edit only
	/** @var list<string> */ public $unsigned = array(); // number variants
	/** @var string */ public $fulltextOperator = "AGAINST"; // printed in the fulltext search box
	/** @var list<string> */ public $functions = array(); // functions used in select
	/** @var list<string> */ public $grouping = array(); // grouping functions used in select
	/** @var string */ public $onActions = "RESTRICT|NO ACTION|CASCADE|SET NULL|SET DEFAULT"; // used in foreign_keys()
	/** @var list<string> */ public $partitionBy = array(); // supported partitioning types
	/** @var string */ public $inout = "IN|OUT|INOUT"; // used in routines
	/** @var string */ public $enumLength = "'(?:''|[^'\\\\]|\\\\.)*'"; // regular expression for parsing enum lengths
	/** @var list<string> */ public $generated = array(); // allowed types of generated columns
	/** @var string */ public $primary = ""; // name of the field identifying a row in drivers without a schema, they compute the fields from the data
	/** @var string */ public $query = ""; // query executed by the last select(), the callers not printing it can print it later

	/** Get the JUSH module of the driver; plugin drivers are not compiled so they carry it inline
	* @return string JavaScript code, empty if the module is merged into jush.js
	*/
	static function jushModule(): string {
		return "";
	}

	/** Get JavaScript expression creating the autocompleter of the query <textarea>, empty if the driver has none
	* @param TableStatus[] $tables
	* @param list<string>|null $statements statements offered at the beginning of a query, null for all
	*/
	static function jushAutocomplete(array $tables, ?array $statements): string {
		$tablesColumns = array();
		foreach ($tables as $table => $status) {
			if (!$status["dependent"]) {
				$tablesColumns[$table] = array();
			}
		}
		foreach (driver()->allFields() as $table => $fields) {
			foreach ($fields as $field) {
				$tablesColumns[$table][] = $field["field"];
			}
		}
		return "jush.autocompleteSql('" . idf_escape("") . "', " . json_encode($tablesColumns) . ", " . json_encode($statements) . ")";
	}

	/** Connect to the database
	* @return Db|string string for error
	*/
	static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
		if (static::$serverFile) {
			$parts = server_parts(array("path" => $server)); // the driver verifies the file itself
		} else {
			$parts = parse_server($server);
			if (
				!$parts
				|| ($parts["scheme"] && !in_array($parts["scheme"], static::$serverSchemes))
				|| ($parts["socket"] && !static::$serverSocket)
				|| ($parts["path"] && !static::$serverPath)
				|| (substr($parts["host"], 0, 1) == "/" && !static::$serverSocket) // socket directory
			) {
				return lang(34);
			}
			if (
				$parts["port"] != ""
				&& ($parts["port"] > 65535 || ($parts["port"] < 1024 && !in_array($parts["port"], static::$serverPorts)))
			) {
				return lang(35);
			}
		}
		$connection = new Db;
		return ($connection->attach($parts, $username, $password) ?: $connection);
	}

	/** Forget the logged user */
	static function disconnect(): void {
	}

	/** Create object for performing database operations */
	function __construct(Db $connection) {
		$this->conn = $connection;
	}

	/** Get all types
	* @return int[] [$type => $maximum_unsigned_length, ...]
	*/
	function types(): array {
		return call_user_func_array('array_merge', array_values($this->types));
	}

	/** Get structured types
	* @return array<list<string>|string> [$description => [$type, ...], ...], a value which is not an array is a type without a description
	*/
	function structuredTypes(): array {
		return array_map('array_keys', $this->types);
	}

	/** Get enum values
	* @param Field $field
	* @return string|void
	*/
	function enumLength(array $field) {
	}

	/** Function used to convert the value inputted by user
	* @param Field $field
	* @return string|void
	*/
	function unconvertFunction(array $field) {
	}

	/** Select data from table
	* @param list<string> $select result of adminer()->selectColumnsProcess()[0]
	* @param list<string> $where result of adminer()->selectSearchProcess()
	* @param list<string> $group result of adminer()->selectColumnsProcess()[1]
	* @param list<string> $order result of adminer()->selectOrderProcess()
	* @param int $limit result of adminer()->selectLimitProcess()
	* @param int $page index of page starting at zero
	* @param bool $print whether to print the query
	* @return Result|bool
	* @uses $_GET["next"] drivers with support("cursor") ignore $page, they get the cursor of the selected page here and set it to the cursor of the following page, "" if there is none
	*/
	function select(string $table, array $select, array $where, array $group, array $order = array(), int $limit = 1, ?int $page = 0, bool $print = false) {
		$is_group = (count($group) < count($select));
		$query = adminer()->selectQueryBuild($select, $where, $group, $order, $limit, $page);
		if (!$query) {
			$query = "SELECT" . limit(
				($_GET["page"] != "last" && $limit && $group && $is_group && JUSH == "sql" ? "SQL_CALC_FOUND_ROWS " : "") . implode(", ", $select) . "\nFROM " . table($table),
				($where ? "\nWHERE " . implode(" AND ", $where) : "") . ($group && $is_group ? "\nGROUP BY " . implode(", ", $group) : "") . ($order ? "\nORDER BY " . implode(", ", $order) : ""),
				$limit,
				($page ? $limit * $page : 0),
				"\n"
			);
		}
		$this->query = $query;
		$start = microtime(true);
		// export gets all rows and doesn't print the query so nothing runs another query (e.g. SHOW WARNINGS) before fetching them
		$return = $this->conn->query($query, (!$limit && !$print ? 1 : 0)); // 1 - MYSQLI_USE_RESULT, unbuffered
		if ($print) {
			echo adminer()->selectQuery($query, $start, !$return);
		}
		return $return;
	}

	/** Delete data from table
	* @param string $queryWhere " WHERE ..."
	* @param int $limit 0 or 1
	* @return Result|bool
	*/
	function delete(string $table, string $queryWhere, int $limit = 0) {
		$query = "FROM " . table($table);
		return queries("DELETE" . ($limit ? limit1($table, $query, $queryWhere) : " $query$queryWhere"));
	}

	/** Update data in table
	* @param string[] $set escaped columns in keys, quoted data in values
	* @param string $queryWhere " WHERE ..."
	* @param int $limit 0 or 1
	* @return Result|bool
	*/
	function update(string $table, array $set, string $queryWhere, int $limit = 0, string $separator = "\n") {
		$values = array();
		foreach ($set as $key => $val) {
			$values[] = "$key = $val";
		}
		$query = table($table) . " SET$separator" . implode(",$separator", $values);
		return queries("UPDATE" . ($limit ? limit1($table, $query, $queryWhere, $separator) : " $query$queryWhere"));
	}

	/** Insert data into table
	* @param string[] $set escaped columns in keys, quoted data in values
	* @return Result|bool
	*/
	function insert(string $table, array $set) {
		return queries("INSERT INTO " . table($table) . ($set
			? " (" . implode(", ", array_keys($set)) . ")\nVALUES (" . implode(", ", $set) . ")"
			: " DEFAULT VALUES"
		) . $this->insertReturning($table));
	}

	/** Get RETURNING clause for INSERT queries (PostgreSQL specific) */
	function insertReturning(string $table): string {
		return "";
	}

	/** Insert or update data in table
	* @param list<string[]> $rows of arrays with escaped columns in keys and quoted data in values
	* @param int[] $primary column names in keys
	* @return Result|bool
	*/
	function insertUpdate(string $table, array $rows, array $primary) {
		// drivers supporting an atomic upsert override this, the others update the row and insert it if nothing was updated
		foreach ($rows as $set) {
			$where = array();
			foreach ($set as $key => $val) {
				if (isset($primary[idf_unescape($key)])) {
					$where[] = "$key = $val";
				}
			}
			if (
				!($where && $this->update($table, $set, " WHERE " . implode(" AND ", $where)) && $this->conn->affected_rows)
				&& !$this->insert($table, $set)
			) {
				return false;
			}
		}
		return true;
	}

	/** Begin transaction
	* @return bool
	*/
	function begin() {
		remember_query("BEGIN");
		return $this->conn->begin();
	}

	/** Commit transaction
	* @return bool
	*/
	function commit() {
		remember_query("COMMIT");
		return $this->conn->commit();
	}

	/** Rollback transaction
	* @return bool
	*/
	function rollback() {
		remember_query("ROLLBACK");
		return $this->conn->rollback();
	}

	/** Return query with a timeout
	* @param int $timeout seconds
	* @return string|void null if the driver doesn't support query timeouts
	*/
	function slowQuery(string $query, int $timeout) {
	}

	/** Get operators usable in select
	* @param ?TableStatus $tableStatus null in the search through all tables
	* @return list<string> a list for a single table must be a superset of the general one
	*/
	function operators(?array $tableStatus): array {
		return array();
	}

	/** Convert column to be searchable
	* @param string $idf escaped column name
	* @param array{op:string, val:string} $val
	* @param Field $field
	*/
	function convertSearch(string $idf, array $val, array $field): string {
		return $idf;
	}

	/** Convert value returned by database to actual value
	* @param array{type: string} $field
	*/
	function value(?string $val, array $field): ?string {
		return (method_exists($this->conn, 'value') ? $this->conn->value($val, $field) : $val);
	}

	/** Quote binary string */
	function quoteBinary(string $s): string {
		return q($s);
	}

	/** Get SQL computing the hexadecimal MD5 of a column, used to identify a row by a value too long for the URL
	* @param Field $field
	* @return string|void null if the column can't be hashed
	*/
	function md5(string $column, array $field) {
	}

	/** Get type name of a result column in the same vocabulary as Field::type
	* @param ResultField $field result of Result::fetch_field()
	* @return string "" if unknown
	*/
	function typeName(\stdClass $field): string {
		// the drivers whose extensions report something else override this method
		return (isset($field->native_type) ? $field->native_type : "");
	}

	/** Get warnings about the last command
	* @return string|void HTML
	*/
	function warnings() {
	}

	/** Get the line of the last error in the query
	* @return int counted from 1, 0 if unknown
	*/
	function errorLine(string $query): int {
		return 0;
	}

	/** Get help link for table
	* @return string|void relative URL
	*/
	function tableHelp(string $name, bool $is_view = false) {
	}

	/** Get tables this table inherits from
	* @return list<array{table: string, ns: string}>
	*/
	function inheritsFrom(string $table): array {
		return array();
	}

	/** Get inherited tables
	* @return list<array{table: string, ns: string}>
	*/
	function inheritedTables(string $table): array {
		return array();
	}

	/** Get partitions info
	* @return Partitions
	*/
	function partitionsInfo(string $table): array {
		return array();
	}

	/** Check if C-style escapes are supported */
	function hasCStyleEscapes(): bool {
		return false;
	}

	/** Check whether found_rows() is only an estimate which should be recounted in small tables */
	function hasEstimatedRows(): bool {
		return false;
	}

	/** Check whether a database or schema belongs to the system */
	function isSystem(string $db, string $schema = ""): bool {
		return information_schema($db, $schema);
	}

	/** Get regular expression matching the start of a line comment; must not match an empty string */
	function lineComment(): string {
		return "--";
	}

	/** Get regular expression matching the start of a block comment ignored by the server */
	function blockComment(): string {
		return '/\*';
	}

	/** Get regular expression matching the start of a comment or a quoted string or identifier */
	function quoteStart(): string {
		return "['\"]|" . $this->blockComment() . "|" . $this->lineComment();
	}

	/** Get regular expression matching the end of what quoteStart() found, with escape sequences in the first group */
	function quoteEnd(string $start): string {
		return ($start == '/*' ? '\*/'
			: (preg_match("(^" . $this->lineComment() . ")", $start) ? "\n"
			: preg_quote($start) . ($this->hasCStyleEscapes() ? '|(\\\\.)' : '')))
		;
	}

	/** Get supported engines
	* @return list<string>
	*/
	function engines(): array {
		return array();
	}

	/** Check whether table supports indexes
	* @param TableStatus $table_status
	*/
	function supportsIndex(array $table_status): bool {
		return !is_view($table_status);
	}

	/** Check whether table indexes can be altered
	* @param TableStatus $table_status
	*/
	function supportsAlterIndex(array $table_status): bool {
		return true;
	}

	/** Check whether the table definition can be altered
	* @param TableStatus $tableStatus
	*/
	function supportsAlterTable(array $tableStatus): bool {
		return true;
	}

	/** Return list of supported index algorithms, first one is default
	 * @param TableStatus $tableStatus
	 * @return list<string>
	 */
	function indexAlgorithms(array $tableStatus): array {
		return array();
	}

	/** Get operator classes usable in indexes
	* @return list<string>
	*/
	function indexOpclasses(): array {
		return array();
	}

	/** Get tables used internally by a table
	* @return list<array{table: string, ns: string}>
	*/
	function shadowTables(string $table): array {
		return array();
	}

	/** Get triggers executing a trigger function
	* @return list<array{ns: string, table: string, trigger: string}>
	*/
	function routineTriggers(string $name): array {
		return array();
	}

	/** Get a condition for a fulltext search
	* @param string $name index name
	* @param Index $index
	*/
	function fulltextSql(string $name, array $index, string $query, bool $boolean): string {
		return "MATCH (" . implode(", ", array_map('Adminer\idf_escape', $index["columns"])) . ") AGAINST ("
			. q($query) . ($boolean ? " IN BOOLEAN MODE" : "") . ")";
	}

	/** Get defined check constraints
	* @return string[] [$name => $clause]
	*/
	function checkConstraints(string $table): array {
		// MariaDB contains CHECK_CONSTRAINTS.TABLE_NAME, MySQL and PostrgreSQL not
		return get_key_vals("SELECT c.CONSTRAINT_NAME, CHECK_CLAUSE
FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS c
JOIN INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
	ON c.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME = t.CONSTRAINT_NAME" . ($this->conn->flavor == 'maria' ? " AND c.TABLE_NAME = " . q($table) : "") . "
WHERE c.CONSTRAINT_SCHEMA = " . q($_GET["ns"] != "" ? $_GET["ns"] : DB) . "
AND t.TABLE_NAME = " . q($table) . (JUSH == "pgsql" ? "
AND CHECK_CLAUSE NOT LIKE '% IS NOT NULL'" : ""), $this->conn); // ignore default IS NOT NULL checks in PostrgreSQL
	}

	/** Get all fields in the current schema
	* @return array<list<array{field:string, null:bool, type:string, length:?numeric-string}>> optionally also 'primary'
	*/
	function allFields(): array {
		$return = array();
		if (JUSH != 'sql' && JUSH != 'mssql') { // the other core drivers override it
			foreach (tables_list() as $table => $type) {
				$return[$table] = array_values(fields($table));
			}
		} elseif (DB != "") {
			// 'primary' is the column name or null because PostgreSQL returns booleans as 't' and 'f' (both truthy) and MS SQL doesn't support them in SELECT
			foreach (
				get_rows("SELECT c.TABLE_NAME AS tab, c.COLUMN_NAME AS field, c.IS_NULLABLE AS nullable,
	c.DATA_TYPE AS type, c.CHARACTER_MAXIMUM_LENGTH AS length,
	" . (JUSH == 'sql' ? "c.COLUMN_KEY = 'PRI'" : "k.COLUMN_NAME") . " AS " . idf_escape("primary") . "
FROM INFORMATION_SCHEMA.COLUMNS c" . (JUSH == 'sql' ? "" : "
LEFT JOIN INFORMATION_SCHEMA.TABLE_CONSTRAINTS t ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND t.CONSTRAINT_TYPE = 'PRIMARY KEY'
LEFT JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
	ON t.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME") . "
WHERE c.TABLE_SCHEMA = " . q($_GET["ns"] != "" ? $_GET["ns"] : DB) . "
ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION", $this->conn) as $row
			) {
				$row["null"] = ($row["nullable"] == "YES");
				$return[$row["tab"]][] = $row;
			}
		}
		return $return;
	}
}

?>
<?php
add_driver("pgsql", "PostgreSQL");

if (isset($_GET["pgsql"])) {
	define('Adminer\DRIVER', "pgsql");

	if (extension_loaded("pgsql") && $_GET["ext"] != "pdo") {
		class PgsqlDb extends SqlDb {
			public $extension = "PgSQL";
			public $timeout = 0;
			private $link, $string;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$db = adminer()->database();
				$port = $server["port"];
				$host = ($server["host"] ?: $server["socket"]); // the socket is passed as the host directory
				$this->string = "host='$host'" . ($port ? " port=$port" : "") . " user='" . addcslashes($username, "'\\") . "' password='" . addcslashes($password, "'\\") . "'";
				$ssl = adminer()->connectSsl();
				if (isset($ssl["mode"])) {
					$this->string .= " sslmode=$ssl[mode]";
				}
				if (strpos($this->string . $db, "\0") !== false) {
					return lang(32); // pg_connect() throws ValueError, the password decrypted by a wrong adminer_key cookie may contain NUL
				}
				$errors = php_errors(function () use ($db) {
					$this->link = pg_connect("$this->string dbname='" . ($db != "" ? addcslashes($db, "'\\") : "postgres") . "'", PGSQL_CONNECT_FORCE_NEW);
					if (!$this->link && $db != "") {
						// try to connect directly with database for performance
						$this->link = pg_connect("$this->string dbname='postgres'", PGSQL_CONNECT_FORCE_NEW);
					}
				});
				if ($this->link) {
					adminer()->executeQuery("SET client_encoding TO 'UTF8'", function () {
						return !pg_set_client_encoding($this->link, "UTF8"); // 0 means success
					});
				}
				return ($this->link ? '' : (string) end($errors));
			}

			function quote(string $string): string {
				return pg_escape_literal($this->link, $string);
			}

			function value(?string $val, array $field): ?string {
				return ($field["type"] == "bytea" && $val !== null ? pg_unescape_bytea($val) : $val);
			}

			function select_db(string $database) {
				if ($database == pg_dbname($this->link)) { // the connection is to the database directly or to postgres if it failed
					return true;
				}
				$errors = php_errors(function () use ($database, &$return) {
					$return = pg_connect("$this->string dbname='" . addcslashes($database, "'\\") . "'", PGSQL_CONNECT_FORCE_NEW);
				});
				if ($return) {
					$this->link = $return;
				} elseif ($errors) {
					$this->error = end($errors);
				}
				return $return;
			}

			function close(): void {
				$this->link = @pg_connect("$this->string dbname='postgres'");
			}

			function query(string $query, bool $unbuffered = false) {
				if (self::$untrusted) {
					// the extended protocol doesn't allow multiple commands, the transaction doesn't allow modifying data
					$result = ($this->execute("BEGIN READ ONLY")
						? $this->execute($query, array())
						: false
					);
				} else {
					$result = $this->execute($query);
				}
				$this->error = "";
				if (!$result) {
					$this->error = pg_last_error($this->link);
					$return = false;
				} elseif (!pg_num_fields($result) && pg_result_status($result) != PGSQL_TUPLES_OK) { // SELECT without columns returns rows
					$this->affected_rows = pg_affected_rows($result);
					$return = true;
				} else {
					$return = new Result($result);
				}
				if (self::$untrusted) {
					$this->execute("COMMIT"); // rollbacks the transaction if the query failed
				}
				if ($this->timeout) {
					$this->timeout = 0;
					$this->query("RESET statement_timeout");
				}
				return $return;
			}

			/** Send a query, the extended protocol used with $params doesn't allow multiple commands
			* @param list<string> $params
			* @return resource|false
			*/
			private function execute(string $query, ?array $params = null) {
				return adminer()->executeQuery($query, function () use ($query, $params) {
					return ($params === null ? @pg_query($this->link, $query) : @pg_query_params($this->link, $query, $params));
				});
			}

			function warnings() {
				if (PHP_VERSION_ID >= 70100) {
					$return = implode("\n", pg_last_notice($this->link, PGSQL_NOTICE_ALL));
					pg_last_notice($this->link, PGSQL_NOTICE_CLEAR);
				} else {
					$return = pg_last_notice($this->link);
				}
				return nl_br(h($return));
			}

			function inTransaction(): bool {
				$status = pg_transaction_status($this->link);
				return $status == PGSQL_TRANSACTION_INTRANS || $status == PGSQL_TRANSACTION_INERROR; // not PGSQL_TRANSACTION_UNKNOWN - the connection is bad
			}

			/** Copy from array into a table
			* @param list<string> $rows
			*/
			function copyFrom(string $table, array $rows): bool {
				$errors = array();
				$return = adminer()->executeQuery("COPY $table FROM stdin", function () use ($table, $rows, &$errors) {
					$errors = php_errors(function () use ($table, $rows, &$return) {
						$return = pg_copy_from($this->link, $table, $rows);
					});
					return $return;
				});
				$this->error = (string) end($errors);
				return $return;
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 0;

			function __construct($result) {
				$this->result = $result;
				$this->num_rows = pg_num_rows($result);
			}

			function fetch_assoc() {
				return pg_fetch_assoc($this->result);
			}

			function fetch_row() {
				return pg_fetch_row($this->result);
			}

			function fetch_field(): \stdClass {
				$column = $this->offset++;
				$return = new \stdClass;
				$return->orgtable = pg_field_table($this->result, $column);
				$return->name = pg_field_name($this->result, $column);
				$return->native_type = pg_field_type($this->result, $column);
				return $return;
			}
		}

	} elseif (extension_loaded("pdo_pgsql")) {
		class PgsqlDb extends PdoDb {
			public $extension = "PDO_PgSQL";
			public $timeout = 0;
			private $string, $username, $password, $database;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$db = adminer()->database();
				$port = $server["port"];
				$host = ($server["host"] ?: $server["socket"]); // the socket is passed as the host directory
				//! client_encoding is supported since 9.1, but we can't yet use min_version here
				$this->string = "pgsql:host='$host'" . ($port ? " port=$port" : "") . " client_encoding=utf8";
				$ssl = adminer()->connectSsl();
				if (isset($ssl["mode"])) {
					$this->string .= " sslmode=$ssl[mode]";
				}
				$this->username = $username;
				$this->password = $password;
				$this->database = ($db != "" ? $db : "postgres");
				return $this->dsn("$this->string dbname='" . addcslashes($this->database, "'\\") . "'", $username, $password);
			}

			function select_db(string $database) {
				if ($database != $this->database) {
					$error = $this->dsn("$this->string dbname='" . addcslashes($database, "'\\") . "'", $this->username, $this->password);
					if ($error != "") {
						$this->error = $error;
						return false;
					}
					$this->database = $database;
				}
				return true;
			}

			function query(string $query, bool $unbuffered = false) {
				$return = (self::$untrusted ? $this->readOnlyQuery($query) : parent::query($query, $unbuffered));
				if ($this->timeout) {
					$this->timeout = 0;
					parent::query("RESET statement_timeout");
				}
				return $return;
			}

			/** Send a query which can't modify data
			* @return PdoResult|bool
			*/
			private function readOnlyQuery(string $query) {
				$this->error = "";
				if (!$this->execute("BEGIN READ ONLY")) {
					return false;
				}
				$return = $this->execute($query, array());
				if ($return) {
					$this->store_result($return);
				}
				$this->execute("COMMIT"); // rollbacks the transaction if the query failed
				return $return;
			}

			/** Send a query and store its error, a prepared statement used with $params doesn't allow multiple commands
			* @param list<string> $params
			* @return PdoResult|false
			*/
			private function execute(string $query, ?array $params = null) {
				return adminer()->executeQuery($query, function () use ($query, $params) {
					/** @var PdoResult|false */
					$result = ($params === null ? $this->pdo->query($query) : $this->pdo->prepare($query));
					if ($result && ($params === null || $result->execute($params))) {
						return $result;
					}
					// prepare() succeeds even for an invalid query, the error is reported by execute()
					list(, $this->errno, $this->error) = ($result ? $result->errorInfo() : $this->pdo->errorInfo());
					if (!$this->error) {
						$this->error = lang(33);
					}
					return false;
				});
			}

			function warnings() {
				// not implemented in PDO_PgSQL as of PHP 7.2.1
			}

			function copyFrom(string $table, array $rows): bool {
				$return = adminer()->executeQuery("COPY $table FROM stdin", function () use ($table, $rows) {
					return $this->pdo->pgsqlCopyFromArray($table, $rows);
				});
				$this->error = idx($this->pdo->errorInfo(), 2) ?: '';
				return $return;
			}

			function close(): void {
			}
		}

	}



	if (class_exists('Adminer\PgsqlDb')) {
		class Db extends PgsqlDb {
			function multi_query(string $query) {
				if (preg_match('~\bCOPY\s+(.+?)\s+FROM\s+stdin;\n?(.*)\n\\\\\.$~is', str_replace("\r\n", "\n", $query), $match)) { // no ^ to allow leading comments
					$rows = explode("\n", $match[2]);
					$this->multi = false; // the result of the previous query would overwrite affected_rows in PdoDb::store_result()
					$this->affected_rows = count($rows);
					return $this->copyFrom($match[1], $rows);
				}
				return parent::multi_query($query);
			}
		}
	}



	class Driver extends SqlDriver {
		static $extensions = array("PgSQL", "PDO_PgSQL");
		static $jush = "pgsql";

		static $serverSocket = true; // the socket directory is used as the host

		public $functions = array("char_length", "lower", "round", "to_hex", "to_timestamp", "upper");
		public $grouping = array("avg", "count", "count distinct", "max", "min", "sum");

		public string $nsOid = "(SELECT oid FROM pg_namespace WHERE nspname = current_schema())";
		/** @var int[] */ private array $userTypes = array(); // [$name => $oid]

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "~", "~*", "!~", "LIKE", "LIKE %%", "ILIKE", "ILIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT ILIKE", "NOT IN", "IS NOT NULL", "SQL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			$connection = parent::connect($server, $username, $password);
			if (is_string($connection)) {
				return $connection;
			}
			$version = get_val("SELECT version()", 0, $connection);
			$connection->flavor = (preg_match('~CockroachDB~', $version) ? 'cockroach' : '');
			$connection->server_info = preg_replace('~^\D*([\d.]+[-\w]*).*~', '\1', $version);
			if (min_version(9, 0, $connection)) {
				$connection->query("SET application_name = 'Adminer'");
			}
			if ($connection->flavor == 'cockroach') { // we don't use "PostgreSQL / CockroachDB" by default because it's too long
				add_driver(DRIVER, "CockroachDB");
			}
			return $connection;
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array( //! arrays
				lang(36) => array("smallint" => 5, "integer" => 10, "bigint" => 19, "boolean" => 1, "numeric" => 0, "real" => 7, "double precision" => 16, "money" => 20),
				lang(37) => array("date" => 10, "time" => 8, "timestamp" => 19, "timestamptz" => 25, "interval" => 0), // without fractions; BC dates or old time zones are longer
				lang(38) => array("character" => 0, "character varying" => 0, "text" => 0, "tsquery" => 0, "tsvector" => 0, "uuid" => 0, "xml" => 0),
				lang(39) => array("bit" => 0, "bit varying" => 0, "bytea" => 0),
				lang(40) => array("cidr" => 43, "inet" => 43, "macaddr" => 17, "macaddr8" => 23, "txid_snapshot" => 0),
				lang(41) => array("box" => 0, "circle" => 0, "line" => 0, "lseg" => 0, "path" => 0, "point" => 0, "polygon" => 0),
			);
			if (min_version(9.2, 0, $connection)) {
				$this->types[lang(38)]["json"] = 4294967295;
				$this->types[lang(42)] = array("int4range" => 0, "int8range" => 0, "numrange" => 0, "daterange" => 0, "tsrange" => 0, "tstzrange" => 0); //! multiranges since 14
				if (min_version(9.4, 0, $connection)) {
					$this->types[lang(38)]["jsonb"] = 4294967295;
				}
			}
			$this->insertFunctions = array(
				"char" => "md5",
				"date|time" => "now",
			);
			$this->editFunctions = array(
				number_type() => "+/-",
				"date|time" => "+ interval/- interval", //! escape
				"char|text" => "||",
			);
			if (min_version(12, 0, $connection)) {
				$this->generated[] = "STORED";
				if (min_version(18, 0, $connection)) {
					$this->generated[] = "VIRTUAL";
				}
			}
			$this->partitionBy = array("RANGE", "LIST");
			if (!$connection->flavor) {
				$this->partitionBy[] = "HASH";
			}
		}

		function enumLength(array $field) {
			$oid = $this->userTypes[$field["type"]];
			return ($oid && !preg_match('~]$~', $field["length"]) ? type_values($oid) : ""); // an array of enums is not an enum
		}

		function setUserTypes(array $types): void {
			$this->userTypes = array_flip($types);
			// $this->types holds maximum lengths, user types have none
			$this->types[lang(0)] = array_fill_keys(array_keys($this->userTypes), 0);
		}

		function insertReturning(string $table): string {
			$auto_increment = array_filter(fields($table), function ($field) {
				return $field['auto_increment'];
			});
			return (count($auto_increment) == 1 ? " RETURNING " . idf_escape(key($auto_increment)) : "");
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$columns = array_keys(reset($rows));
			$conflict = array();
			$update = array();
			foreach ($columns as $key) {
				if (isset($primary[idf_unescape($key)])) {
					$conflict[] = $key;
				} else {
					$update[] = "$key = EXCLUDED.$key";
				}
			}
			// ON CONFLICT is supported since PostgreSQL 9.5 and it needs all the conflicting columns
			if (!$conflict || !min_version(9.5) || count($conflict) != count($primary)) {
				return parent::insertUpdate($table, $rows, $primary);
			}
			$prefix = "INSERT INTO " . table($table) . " (" . implode(", ", $columns) . ") VALUES\n";
			$suffix = "\nON CONFLICT (" . implode(", ", $conflict) . ")" . ($update ? " DO UPDATE SET " . implode(", ", $update) : " DO NOTHING");
			$values = array();
			$length = 0;
			foreach ($rows as $set) {
				$value = "(" . implode(", ", $set) . ")";
				if ($values && strlen($prefix) + $length + strlen($value) + strlen($suffix) > 1e6) { // 1e6 - the same limit as in MySQL, PostgreSQL has none
					if (!queries($prefix . implode(",\n", $values) . $suffix)) {
						return false;
					}
					$values = array();
					$length = 0;
				}
				$values[] = $value;
				$length += strlen($value) + 2; // 2 - strlen(",\n")
			}
			return queries($prefix . implode(",\n", $values) . $suffix);
		}

		function slowQuery(string $query, int $timeout) {
			$this->conn->query("SET statement_timeout = " . (1000 * $timeout));
			$this->conn->timeout = 1000 * $timeout;
			return $query;
		}

		function convertSearch(string $idf, array $val, array $field): string {
			// comparing the text representation never fails but it can't use an index and the text can differ from the displayed value, e.g. 10.0.0.1/32 in inet
			$pattern = preg_match('(LIKE|^!?~)', $val["op"]); // the parentheses are the delimiters because ~ is an operator
			// the types are listed instead of matching substrings because a user type can be named e.g. enum and it supports no operator
			$native = preg_match('~^(character( varying)?|text|citext|bpchar|name)$~', $field["type"])
				|| (!$pattern && preg_match('~' . number_type() . '|^(date|time|timetz|timestamp|timestamptz|boolean|uuid|inet|cidr|macaddr8?)$~', $field["type"]));
			return ($native && !preg_match('~\[]$~', $field["full_type"]) // an array has the type of its elements
				? $idf
				: "CAST($idf AS text)"
			);
		}

		function quoteBinary(string $s): string {
			return "decode('" . bin2hex($s) . "', 'hex')"; // '\x...' requires standard_conforming_strings
		}

		function md5(string $column, array $field) {
			if (is_blob($field) || preg_match('~' . text_type() . '~', $field["type"])) {
				return "MD5($column)";
			}
		}

		function warnings() {
			return $this->conn->warnings();
		}

		function errorLine(string $query): int {
			return (preg_match('~^LINE (\d+):~m', $this->conn->error, $match) ? (int) $match[1] : 0); // the message quotes the line with the error
		}

		function tableHelp(string $name, bool $is_view = false) {
			$links = array(
				"information_schema" => "infoschema",
				"pg_catalog" => ($is_view ? "view" : "catalog"),
			);
			$link = $links[$_GET["ns"]];
			if ($link) {
				return "$link-" . str_replace("_", "-", $name) . ".html";
			}
		}

		function inheritsFrom(string $table): array {
			return get_rows(
				"SELECT relname AS table, nspname AS ns FROM pg_class JOIN pg_inherits ON inhparent = oid JOIN pg_namespace ON relnamespace = pg_namespace.oid WHERE inhrelid = "
					. $this->tableOid($table) . " ORDER BY 2, 1"
			);
		}

		function inheritedTables(string $table): array {
			return get_rows(
				"SELECT relname AS table, nspname AS ns FROM pg_inherits JOIN pg_class ON inhrelid = oid JOIN pg_namespace ON relnamespace = pg_namespace.oid WHERE inhparent = "
					. $this->tableOid($table) . " ORDER BY 2, 1"
			);
		}

		function partitionsInfo(string $table): array {
			$row = (min_version(10) ? $this->conn->query("SELECT * FROM pg_partitioned_table WHERE partrelid = " . $this->tableOid($table))->fetch_assoc() : null);
			if ($row) {
				$attrs = get_vals("SELECT attname FROM pg_attribute WHERE attrelid = $row[partrelid] AND attnum IN (" . str_replace(" ", ", ", $row["partattrs"]) . ")"); //! ordering
				$by = array('h' => 'HASH', 'l' => 'LIST', 'r' => 'RANGE');
				return array(
					"partition_by" => $by[$row["partstrat"]],
					"partition" => implode(", ", array_map('Adminer\idf_escape', $attrs)),
				);
			}
			return array();
		}

		function routineTriggers(string $name): array {
			return get_rows("SELECT nspname AS ns, relname AS table, tgname AS trigger
FROM pg_trigger
JOIN pg_class ON tgrelid = pg_class.oid
JOIN pg_namespace ON relnamespace = pg_namespace.oid
WHERE NOT tgisinternal AND tgfoid = substring(" . q($name) . ", '[0-9]+\$')::oid
ORDER BY 1, 2, 3");
		}

		function tableOid(string $table): string {
			return "(SELECT oid FROM pg_class WHERE relnamespace = $this->nsOid AND relname = " . q($table) . " AND relkind IN ('r', 'm', 'v', 'f', 'p'))";
		}

		function allFields(): array {
			// information_schema is slow here, it reads the constraints of the whole database and checks the privileges of every row
			$return = array();
			$rows = get_rows("SELECT c.relname AS tab, a.attname AS field, a.attnotnull::int,
	format_type(a.atttypid, a.atttypmod) AS full_type, i.indrelid AS primary
FROM pg_class c
JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
LEFT JOIN pg_index i ON i.indrelid = c.oid AND i.indisprimary AND a.attnum = ANY(i.indkey)
WHERE c.relnamespace = $this->nsOid
AND c.relkind IN ('r', 'm', 'v', 'f', 'p')" . (min_version(10) ? "
AND c.relispartition IS NOT TRUE" /* CockroachDB returns NULL */ : "") . "
ORDER BY c.relname, a.attnum", $this->conn);
			foreach ($rows as $row) {
				parse_full_type($row);
				$row["null"] = !$row["attnotnull"];
				$return[$row["tab"]][] = $row;
			}
			return $return;
		}

		function indexAlgorithms(array $tableStatus): array {
			static $return = array();
			if (!$return) {
				$return = get_vals("SELECT amname FROM pg_am" . (min_version(9.6) ? " WHERE amtype = 'i'" : "")
					. " ORDER BY amname = '" . ($this->conn->flavor == 'cockroach' ? "prefix" : "btree") . "' DESC, amname");
			}
			return $return;
		}

		function indexOpclasses(): array {
			static $return = array();
			if (!$return && $this->conn->flavor != 'cockroach') {
				$return = get_vals("SELECT DISTINCT opcname FROM pg_catalog.pg_opclass WHERE NOT opcdefault ORDER BY opcname");
			}
			return $return;
		}

		function supportsIndex(array $table_status): bool {
			// returns true for "materialized view"
			return $table_status["Engine"] != "view";
		}

		function hasCStyleEscapes(): bool {
			static $c_style;
			if ($c_style === null) {
				$c_style = (get_val("SHOW standard_conforming_strings", 0, $this->conn) == "off");
			}
			return $c_style;
		}

		function quoteStart(): string {
			return "(?<![\\w\$\x80-\xFF])[eE]'|\\\$(?:[a-zA-Z]\\w*)?\\\$|" . parent::quoteStart();
		}

		function quoteEnd(string $start): string {
			return (preg_match("~^e'~i", $start) ? "'|(\\\\.)" : parent::quoteEnd($start));
		}

		function hasEstimatedRows(): bool {
			return true; // EXPLAIN
		}

		function isSystem(string $db, string $schema = ""): bool {
			return ($schema != ""
				? information_schema($db, $schema) || preg_match('~^pg_~', $schema) // the server reserves the prefix pg_ for system schemas, e.g. pg_temp_1
				: in_array($db, array("postgres", "template1")) || ($this->conn->flavor == 'cockroach' && $db == "system")
			);
		}
	}



	function idf_escape(string $idf): string {
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table(string $idf): string {
		// the export qualifies the names unless it selects the schema by search_path which the other pages use
		return ($_POST["schema_style"] === "" && $_GET["ns"] != "" ? idf_escape($_GET["ns"]) . "." : "") . idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		return get_vals("SELECT datname FROM pg_database
WHERE datallowconn = TRUE AND has_database_privilege(datname, 'CONNECT')
ORDER BY datname");
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return (preg_match('~^INTO~', $query)
			? limit($query, $where, 1, 0, $separator)
			: " $query" . (is_view(table_status1($table)) ? $where : $separator . "WHERE (tableoid, ctid) = (SELECT tableoid, ctid FROM " . table($table) . $where . $separator . "LIMIT 1)")
		);
	}

	function db_collation(string $db, array $collations): ?string {
		static $return; // the database list asks for each database
		if ($return === null) {
			$return = get_key_vals("SELECT datname, datcollate FROM pg_database");
		}
		return $return[$db];
	}

	function logged_user(): string {
		return get_val("SELECT user");
	}

	function tables_list(): array {
		$query = "SELECT table_name, table_type FROM information_schema.tables WHERE table_schema = current_schema()";
		if (support("materializedview")) {
			$query .= "
UNION ALL
SELECT matviewname, 'MATERIALIZED VIEW'
FROM pg_matviews
WHERE schemaname = current_schema()";
		}
		$query .= "
ORDER BY 1";
		return get_key_vals($query);
	}

	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			if (connection()->select_db($db)) {
				$return[$db] = count(tables_list());
			}
		}
		return $return;
	}

	function table_status(string $name = "", bool $fast = false): array {
		static $has_size;
		if ($has_size === null) {
			// https://github.com/cockroachdb/cockroach/issues/40391
			$has_size = get_val("SELECT 'pg_table_size'::regproc");
		}
		$sequences = (!$fast && min_version(10)); // pg_sequences is available since PostgreSQL 10
		$return = array();
		foreach (
			get_rows("SELECT
	relname AS \"Name\",
	CASE relkind WHEN 'v' THEN 'view' WHEN 'm' THEN 'materialized view' ELSE 'table' END AS \"Engine\"" . ($has_size ? ",
	pg_table_size(c.oid) AS \"Data_length\",
	pg_indexes_size(c.oid) AS \"Index_length\"" : "") . ",
	obj_description(c.oid, 'pg_class') AS \"Comment\",
	" . (min_version(12) ? "''" : "CASE WHEN relhasoids THEN 'oid' ELSE '' END") . " AS \"Oid\",
	reltuples AS \"Rows\",
	EXISTS (SELECT 1 FROM pg_index WHERE indrelid = c.oid AND NOT indisvalid)::int AS invalid_index,
	" . ($sequences ? "seq.last_value" : "NULL") . " AS \"Auto_increment\"" . (min_version(10) ? ",
	relispartition::int AS dependent,
	CASE WHEN relispartition THEN (SELECT p.relname FROM pg_inherits JOIN pg_class p ON p.oid = inhparent WHERE inhrelid = c.oid) END AS partition_of" : "") . "
FROM pg_class c
" . ($sequences ? "LEFT JOIN (
	SELECT d.refobjid, max(s.last_value) AS last_value
	FROM pg_depend d
	JOIN pg_class sc ON sc.oid = d.objid AND sc.relkind = 'S' AND sc.relnamespace = " . driver()->nsOid . "
	JOIN pg_sequences s ON s.schemaname = current_schema() AND s.sequencename = sc.relname
	WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
	" . ($name != "" ? "AND d.refobjid = " . driver()->tableOid($name) : "") . "
	GROUP BY d.refobjid
) seq ON seq.refobjid = c.oid
" : "") . "WHERE relkind IN ('r', 'm', 'v', 'f', 'p')
AND relnamespace = " . driver()->nsOid . "
" . ($name != "" ? "AND relname = " . q($name) : "ORDER BY relname")) as $row
		) {
			$return[$row["Name"]] = $row;
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return in_array($table_status["Engine"], array("view", "materialized view"));
	}

	function fk_support(array $table_status): bool {
		return true;
	}

	/** Compute 'type' and 'length' from 'full_type' returned by format_type() and normalize 'full_type'
	* @param mixed[] $row modified in place
	*/
	function parse_full_type(array &$row): void {
		static $aliases = array(
			'timestamp without time zone' => 'timestamp',
			'timestamp with time zone' => 'timestamptz',
			'time without time zone' => 'time',
			'time with time zone' => 'timetz',
		);
		preg_match('~([^([]+)(\((.*)\))?([a-z ]+)?((\[[0-9]*])*)$~', $row["full_type"], $match);
		list(, $type, $length, $row["length"], $addon, $array) = $match;
		$row["length"] .= $array;
		$check_type = $type . $addon;
		if (isset($aliases[$check_type])) {
			$row["type"] = $aliases[$check_type];
			$row["full_type"] = $row["type"] . $length . $array;
		} else {
			$unescaped = idf_unescape($type);
			$row["type"] = (is_user_type($unescaped) ? $unescaped : $type); // format_type() quotes e.g. "Status", process_type() and full_type_sql() quote it back
			$row["full_type"] = $row["type"] . $length . $addon . $array;
		}
	}

	function fields(string $table): array {
		$return = array();
		foreach (
			get_rows("SELECT
	a.attname AS field,
	format_type(a.atttypid, a.atttypmod) AS full_type,
	pg_get_expr(d.adbin, d.adrelid) AS default,
	a.attnotnull::int,
	i.indrelid AS primary,
	t.typcategory,
	col_description(a.attrelid, a.attnum) AS comment" . (min_version(10) ? ",
	a.attidentity" . (min_version(12) ? ",
	a.attgenerated" : "") : "") . "
FROM pg_attribute a
JOIN pg_type t ON t.oid = a.atttypid
LEFT JOIN pg_attrdef d ON a.attrelid = d.adrelid AND a.attnum = d.adnum
LEFT JOIN pg_index i ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey) AND i.indisprimary
WHERE a.attrelid = " . driver()->tableOid($table) . "
AND NOT a.attisdropped
AND a.attnum > 0
ORDER BY a.attnum") as $row
		) {
			//! collation
			parse_full_type($row);
			// a literal is a string cast to the column type, NULL, a number or a boolean
			$row["default_sql"] = ($row["default"] !== null && !$row["attidentity"] && !$row["attgenerated"]
				&& !preg_match("~^(('(?:[^']|'')*'|NULL)(::[^,)]+)?|[-+]?[\\d.]+|true|false)$~s", $row["default"]));
			if (in_array($row['attidentity'], array('a', 'd'))) {
				$row['default'] = 'GENERATED ' . ($row['attidentity'] == 'd' ? 'BY DEFAULT' : 'ALWAYS') . ' AS IDENTITY';
			}
			$row["generated"] = idx(array("s" => "STORED", "v" => "VIRTUAL"), $row["attgenerated"], "");
			$row["composite"] = ($row["typcategory"] == "C"); // 'C' - a composite type, a domain over it or a table row type; an array of them is 'A'
			$row["null"] = !$row["attnotnull"];
			$row["auto_increment"] = $row['attidentity'] || preg_match('~^nextval\(~i', $row["default"])
				|| preg_match('~^unique_rowid\(~', $row["default"]); // CockroachDB
			$row["privileges"] = array("insert" => 1, "select" => 1, "update" => 1, "where" => 1, "order" => 1);
			// strip only the cast of a literal or NULL, e.g. not ARRAY[]::text[] which would lose its type
			if (!$row['generated'] && preg_match('~(.+)::[^,)]+(.*)~', $row["default"], $match) && ($match[2] != "" || preg_match("~^('.*'|NULL)\$~s", $match[1]))) {
				$row["default"] = ($match[1] == "NULL" ? null : idf_unescape($match[1]) . $match[2]);
			}
			$return[$row["field"]] = $row;
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$connection2 = connection($connection2);
		$return = array();
		$table_oid = driver()->tableOid($table);
		$columns = get_key_vals("SELECT attnum, attname FROM pg_attribute WHERE attrelid = $table_oid AND attnum > 0", $connection2);
		foreach (
			get_rows("SELECT relname, indisunique::int, indisprimary::int, indisvalid::int, indkey, indoption, amname,
	pg_get_expr(indpred, indrelid, true) AS partial, pg_get_expr(indexprs, indrelid) AS indexpr" . ($connection2->flavor == 'cockroach' ? "" : ",
	(SELECT string_agg(CASE WHEN opcdefault THEN '' ELSE opcname END, ' ' ORDER BY s)
		FROM generate_subscripts(indclass, 1) AS s JOIN pg_catalog.pg_opclass ON pg_opclass.oid = indclass[s]) AS opclasses") . "
FROM pg_index
JOIN pg_class ON indexrelid = oid
JOIN pg_am ON pg_am.oid = pg_class.relam
WHERE indrelid = $table_oid
ORDER BY indisprimary DESC, indisunique DESC", $connection2) as $row
		) {
			$relname = $row["relname"];
			$return[$relname]["type"] = ($row["indisprimary"] ? "PRIMARY" : ($row["indisunique"] ? "UNIQUE" : "INDEX"));
			$return[$relname]["columns"] = array();
			$return[$relname]["descs"] = array();
			$return[$relname]["algorithm"] = $row["amname"];
			$return[$relname]["partial"] = $row["partial"];
			$return[$relname]["invalid"] = !$row["indisvalid"]; // left by a failed CREATE INDEX CONCURRENTLY, a unique one doesn't enforce uniqueness
			$indexpr = preg_split('~(?<=\)), (?=\()~', $row["indexpr"]); //! '), (' used in expression
			foreach (explode(" ", $row["indkey"]) as $indkey) {
				$return[$relname]["columns"][] = ($indkey ? $columns[$indkey] : array_shift($indexpr));
			}
			foreach (explode(" ", $row["indoption"]) as $indoption) {
				$return[$relname]["descs"][] = (intval($indoption) & 1 ? '1' : null); // 1 - INDOPTION_DESC
			}
			$return[$relname]["opclasses"] = ($row["opclasses"] != "" ? explode(" ", $row["opclasses"]) : array());
			$return[$relname]["lengths"] = array();
		}
		return $return;
	}

	function foreign_keys(string $table): array {
		$return = array();
		foreach (
			get_rows("SELECT conname, condeferrable::int AS deferrable, condeferred::int AS deferred, pg_get_constraintdef(oid) AS definition
FROM pg_constraint
WHERE conrelid = " . driver()->tableOid($table) . "
AND contype = 'f'::char
ORDER BY conkey, conname") as $row
		) {
			$row['deferrable'] = ($row['deferrable'] ? '' : 'NOT ') . 'DEFERRABLE' . ($row['deferred'] ? ' INITIALLY DEFERRED' : '');
			if (preg_match('~FOREIGN KEY\s*\((.+)\)\s*REFERENCES (.+)\((.+)\)(.*)$~iA', $row['definition'], $match)) {
				$row['source'] = array_map('Adminer\idf_unescape', array_map('trim', explode(',', $match[1])));
				if (preg_match('~^(("([^"]|"")+"|[^"]+)\.)?"?("([^"]|"")+"|[^"]+)$~', $match[2], $match2)) {
					$row['ns'] = idf_unescape($match2[2]);
					$row['table'] = idf_unescape($match2[4]);
				}
				$row['target'] = array_map('Adminer\idf_unescape', array_map('trim', explode(',', $match[3])));
				$row['on_delete'] = (preg_match("~ON DELETE (" . driver()->onActions . ")~", $match[4], $match2) ? $match2[1] : 'NO ACTION');
				$row['on_update'] = (preg_match("~ON UPDATE (" . driver()->onActions . ")~", $match[4], $match2) ? $match2[1] : 'NO ACTION');
				$return[$row['conname']] = $row;
			}
		}
		return $return;
	}

	function view(string $name): array {
		return array("select" => trim(get_val("SELECT pg_get_viewdef(" . driver()->tableOid($name) . ")")));
	}

	function collations(): array {
		// only LOCALE of a new database, columns use collation names and an existing database can't change it
		return (isset($_GET["database"]) && DB == "" && connection()->flavor != 'cockroach' && min_version(13)
			? get_vals("SELECT DISTINCT collcollate FROM pg_collation WHERE collprovider = 'c' ORDER BY 1") // not filtered by encoding
			: array()
		);
	}

	function information_schema(string $db, string $schema = ""): bool {
		// pg_temp_* holds the session's temporary tables so it is writable
		$system = array("information_schema", "pg_catalog", "pg_toast");
		if (connection()->flavor == 'cockroach') {
			$system[] = "crdb_internal";
			$system[] = "pg_extension";
		}
		return in_array($schema != "" ? $schema : get_schema(), $system);
	}

	function error(): string {
		$return = h(connection()->error);
		if (preg_match('~^(.*\n)?([^\n]*)\n( *)\^(\n.*)?$~s', $return, $match)) {
			$return = $match[1] . preg_replace('~((?:[^&]|&[^;]*;){' . strlen($match[3]) . '})(.*)~', '\1<b>\2</b>', $match[2]) . $match[4];
		}
		return nl_br($return);
	}

	function create_database(string $db, string $collation) {
		return queries("CREATE DATABASE " . idf_escape($db) . ($collation ? " TEMPLATE template0 LOCALE " . q($collation) : "")); // template1 accepts only its own locale
	}

	function drop_databases(array $databases): bool {
		connection()->close();
		return apply_queries("DROP DATABASE", $databases, 'Adminer\idf_escape');
	}

	function rename_database(string $name, string $collation): bool {
		connection()->close();
		return !!queries("ALTER DATABASE " . idf_escape(DB) . " RENAME TO " . idf_escape($name));
	}

	function auto_increment(): string {
		return "";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = array();
		$queries = array();
		if ($table != "" && $table != $name) {
			$queries[] = "ALTER TABLE " . table($table) . " RENAME TO " . table($name);
		}
		$sequence = "";
		$orig_fields = ($table != "" ? fields($table) : array());
		foreach ($fields as $field) {
			$column = idf_escape($field[0]);
			$val = $field[1];
			if (!$val) {
				$alter[] = "DROP $column";
			} else {
				$orig_field = $orig_fields[$field[0]];
				$orig = ($orig_field ? process_field($orig_field, $orig_field) : array()); // only the changed parts are altered
				$val5 = $val[5];
				unset($val[5]);
				if ($field[0] == "") {
					if (isset($val[6])) { // auto_increment
						$val[1] = ($val[1] == " bigint" ? " big" : ($val[1] == " smallint" ? " small" : " ")) . "serial";
					}
					$alter[] = ($table != "" ? "ADD " : "  ") . implode($val);
					if (isset($val[6])) {
						$alter[] = ($table != "" ? "ADD" : " ") . " PRIMARY KEY ($val[0])";
					}
				} else {
					if ($column != $val[0]) {
						$queries[] = "ALTER TABLE " . table($name) . " RENAME $column TO $val[0]";
					}
					if ($val[1] != $orig[1]) {
						$alter[] = "ALTER $column TYPE$val[1]";
					}
					if ($val[3] != $orig[3] || isset($val[6]) != isset($orig[6])) {
						$sequence_name = $table . "_" . idf_unescape($val[0]) . "_seq";
						$alter[] = "ALTER $column " . ($val[3] ? "SET" . preg_replace('~GENERATED ALWAYS(.*) (STORED|VIRTUAL)~', 'EXPRESSION\1', $val[3])
							: (isset($val[6]) ? "SET DEFAULT nextval(" . q($sequence_name) . ")"
							: "DROP DEFAULT" //! change to DROP EXPRESSION with generated columns
						));
						if (isset($val[6])) {
							$sequence = "CREATE SEQUENCE IF NOT EXISTS " . idf_escape($sequence_name) . " OWNED BY " . idf_escape($table) . ".$val[0]";
						}
					}
					if ($val[2] != $orig[2]) {
						$alter[] = "ALTER $column " . ($val[2] == " NULL" ? "DROP NOT" : "SET") . $val[2];
					}
				}
				if ($val5 != $orig[5]) {
					$queries[] = "COMMENT ON COLUMN " . table($name) . ".$val[0] IS " . ($val5 != "" ? substr($val5, 9) : "''");
				}
			}
		}
		if ($table == "") {
			$alter = array_merge($alter, $foreign);
			$status = "";
			if ($partitioning) {
				$cockroach = (connection()->flavor == 'cockroach');
				$status = " PARTITION BY $partitioning[partition_by]($partitioning[partition])";
				if ($partitioning["partition_by"] == 'HASH') {
					$partitions = +$partitioning["partitions"];
					for ($i=0; $i < $partitions; $i++) {
						$queries[] = "CREATE TABLE " . idf_escape($name . "_$i") . " PARTITION OF " . idf_escape($name) . " FOR VALUES WITH (MODULUS $partitions, REMAINDER $i)";
					}
				} else {
					$prev = "MINVALUE";
					foreach ($partitioning["partition_names"] as $i => $val) {
						$value = $partitioning["partition_values"][$i];
						$partition = " VALUES " . ($partitioning["partition_by"] == 'LIST' ? "IN ($value)" : "FROM ($prev) TO ($value)");
						if ($cockroach) {
							$status .= ($i ? "," : " (") . "\n  PARTITION " . (preg_match('~^DEFAULT$~i', $val) ? $val : idf_escape($val)) . "$partition";
						} else {
							$queries[] = "CREATE TABLE " . idf_escape($name . "_$val") . " PARTITION OF " . idf_escape($name) . " FOR$partition";
						}
						$prev = $value;
					}
					$status .= ($cockroach ? "\n)" : "");
				}
			}
			array_unshift($queries, "CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)$status");
		} else {
			if ($alter) {
				array_unshift($queries, "ALTER TABLE " . table($table) . "\n" . implode(",\n", $alter));
			}
			if ($foreign) {
				$queries[] = "ALTER TABLE " . table($name) . "\n" . implode(",\n", $foreign); // after renaming the columns and the table
			}
		}
		if ($sequence) {
			array_unshift($queries, $sequence);
		}
		if ($comment !== null) {
			$queries[] = "COMMENT ON TABLE " . table($name) . " IS " . q($comment);
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		if ($auto_increment != "") {
			// the auto increment column is found after the alter because it could be added or renamed by it
			foreach (fields($name) as $field_name => $field) {
				if ($field["auto_increment"]) {
					return !!queries("SELECT setval(pg_get_serial_sequence(" . q(table($name)) . ", " . q($field_name) . "), $auto_increment)");
				}
			}
		}
		return true;
	}

	function alter_indexes(string $table, $alter) {
		$create = array();
		$drop = array();
		$queries = array();
		$concurrently = (support("concurrent_indexes") && $_POST["concurrently"] ? " CONCURRENTLY" : "");
		foreach ($alter as $val) {
			if (
				$val[0] == "UNIQUE" && $val[2] == "DROP"
				&& !get_val("SELECT 1 FROM pg_constraint JOIN pg_class ON conindid = pg_class.oid WHERE conrelid = " . driver()->tableOid($table) . " AND relname = " . q($val[1]))
			) {
				$val[0] = "INDEX"; // CREATE UNIQUE INDEX without a constraint, e.g. an invalid one
			}
			if ($val[0] != "INDEX") {
				//! descending UNIQUE indexes result in syntax error
				$create[] = ($val[2] == "DROP"
					? "\nDROP CONSTRAINT " . idf_escape($val[1])
					: "\nADD" . ($val[1] != "" ? " CONSTRAINT " . idf_escape($val[1]) : "") . " $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . "(" . implode(", ", $val[2]) . ")"
				);
			} elseif ($val[2] == "DROP") {
				$drop[] = idf_escape($val[1]);
			} else {
				$queries[] = "CREATE INDEX$concurrently " . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_"))
					. " ON " . table($table)
					. ($val[3] ? " USING $val[3]" : "")
					. " (" . implode(", ", $val[2]) . ")"
					. ($val[4] ? " WHERE $val[4]" : "")
				;
			}
		}
		if ($create) {
			array_unshift($queries, "ALTER TABLE " . table($table) . implode(",", $create));
		}
		if ($drop) {
			// DROP INDEX CONCURRENTLY accepts only one index
			$queries = array_merge(($concurrently
				? array_map(function ($idf) {
					return "DROP INDEX CONCURRENTLY $idf";
				}, $drop)
				: array("DROP INDEX " . implode(", ", $drop))
			), $queries);
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function truncate_tables(array $tables): bool {
		return !!queries("TRUNCATE " . implode(", ", array_map('Adminer\table', $tables)));
	}

	/** Group tables and views by the command dropping them
	* @param TableStatus[] $tables
	* @return array<string, list<string>> [$kind => [$table]] dropping the objects of one kind by a single command succeeds even if they depend on each other
	*/
	function drop_kinds(array $tables): array {
		$return = array("MATERIALIZED VIEW" => array(), "VIEW" => array(), "TABLE" => array()); // views are dropped first, they can depend on the tables
		foreach ($tables as $name => $table_status) {
			//! foreign tables have Engine 'table' but they need DROP FOREIGN TABLE
			$return[strtoupper($table_status["Engine"])][] = table($name);
		}
		return array_filter($return);
	}

	function drop_views(array $views) {
		return drop_tables($views);
	}

	function drop_tables(array $tables) {
		$statuses = array();
		foreach ($tables as $table) {
			$statuses[$table] = table_status1($table);
		}
		foreach (drop_kinds($statuses) as $kind => $names) {
			if (!queries("DROP $kind " . implode(", ", $names))) {
				return false;
			}
		}
		return true;
	}

	function move_tables(array $tables, array $views, string $target): bool {
		foreach (array_merge($tables, $views) as $table) {
			$status = table_status1($table);
			if (!queries("ALTER " . strtoupper($status["Engine"]) . " " . table($table) . " SET SCHEMA " . idf_escape($target))) {
				return false;
			}
		}
		return true;
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array("Statement" => "EXECUTE PROCEDURE ()");
		}
		$columns = array();
		$where = "WHERE trigger_schema = current_schema() AND event_object_table = " . q($table) . " AND trigger_name = " . q($name);
		foreach (get_rows("SELECT * FROM information_schema.triggered_update_columns $where") as $row) {
			$columns[] = $row["event_object_column"];
		}
		$return = array();
		foreach (
			get_rows('SELECT trigger_name AS "Trigger", action_timing AS "Timing", event_manipulation AS "Event", \'FOR EACH \' || action_orientation AS "Type", action_statement AS "Statement"
FROM information_schema.triggers' . "
$where
ORDER BY event_manipulation DESC") as $row
		) {
			if ($columns && $row["Event"] == "UPDATE") {
				$row["Event"] .= " OF";
			}
			$row["Of"] = implode(", ", $columns);
			if ($return) {
				$row["Event"] .= " OR $return[Event]";
			}
			$return = $row;
		}
		return $return;
	}

	function triggers(string $table): array {
		$return = array();
		$functions = array();
		foreach (
			get_rows('SELECT t.tgname, r.routine_schema AS ns, r.specific_name AS function, r.routine_name AS name
FROM pg_catalog.pg_trigger t
JOIN information_schema.routines r ON substring(r.specific_name, \'[0-9]+$\')::oid = t.tgfoid
WHERE NOT t.tgisinternal AND t.tgrelid = (
	SELECT c.oid FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ' . q($table) . '
)') as $row
		) { // information_schema.routines lists only the functions accessible to the user
			$functions[array_shift($row)] = $row;
		}
		foreach (get_rows("SELECT * FROM information_schema.triggers WHERE trigger_schema = current_schema() AND event_object_table = " . q($table)) as $row) {
			$trigger = trigger($row["trigger_name"], $table);
			$return[$trigger["Trigger"]] = array($trigger["Timing"], $trigger["Event"]);
			if ($functions[$trigger["Trigger"]]) {
				$return[$trigger["Trigger"]][] = $functions[$trigger["Trigger"]];
			}
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER"),
			"Event" => array(
				"INSERT", "UPDATE", "UPDATE OF", "DELETE",
				"INSERT OR UPDATE", "INSERT OR UPDATE OF", "DELETE OR INSERT", "DELETE OR UPDATE", "DELETE OR UPDATE OF",
				"DELETE OR INSERT OR UPDATE", "DELETE OR INSERT OR UPDATE OF",
			),
			"Type" => array("FOR EACH ROW", "FOR EACH STATEMENT"),
		);
	}

	function routine(string $name, string $type): array {
		$options = routine_options($type);
		// the characteristics are not in information_schema, let the server compose the SQL clauses so that we don't depend on the boolean representation
		$selects = array_intersect_key(array(
			"VOLATILITY" => "CASE p.provolatile WHEN 'i' THEN 'IMMUTABLE' WHEN 's' THEN 'STABLE' ELSE 'VOLATILE' END",
			"NULL_INPUT" => "CASE WHEN p.proisstrict THEN 'RETURNS NULL ON NULL INPUT' ELSE 'CALLED ON NULL INPUT' END",
			"SECURITY" => "CASE WHEN p.prosecdef THEN 'SECURITY DEFINER' ELSE 'SECURITY INVOKER' END",
			"PARALLEL" => "CASE p.proparallel WHEN 's' THEN 'PARALLEL SAFE' WHEN 'r' THEN 'PARALLEL RESTRICTED' ELSE 'PARALLEL UNSAFE' END",
		), $options);
		foreach ($selects as $key => $select) {
			$selects[$key] = "$select AS \"$key\"";
		}
		$rows = get_rows('SELECT r.routine_definition AS definition, LOWER(r.external_language) AS language, ' . ($selects ? implode(', ', $selects) . ', ' : '') . 'r.*
FROM information_schema.routines r
LEFT JOIN pg_catalog.pg_proc p ON p.oid::text = substring(r.specific_name, \'[0-9]+$\')
WHERE r.routine_schema = current_schema() AND r.specific_name = ' . q($name)); // LEFT JOIN - the characteristics fall back to the defaults if the OID cannot be found
		if (!$rows) {
			return array();
		}
		$return = $rows[0];
		$return["definition"] = trim("$return[definition]", "\r\n"); // create_routine() puts the body between newlines
		$return["options"] = array_intersect_key($return, $options);
		$return["returns"] = array("type" => preg_replace('~^_(.*)~', '\1[]', "$return[type_udt_name]")); // _int4 - array of int4
		$return["fields"] = get_rows("SELECT COALESCE(parameter_name, ordinal_position::text) AS field,
	CASE data_type WHEN 'USER-DEFINED' THEN udt_name WHEN 'ARRAY' THEN substr(udt_name, 2) || '[]' ELSE data_type END AS type,
	character_maximum_length AS length, parameter_mode AS inout, parameter_default AS \"default\", TRUE AS \"null\"
FROM information_schema.parameters
WHERE specific_schema = current_schema() AND specific_name = " . q($name) . "
ORDER BY ordinal_position");
		return $return;
	}

	function routines(): array {
		return get_rows('SELECT specific_name AS "SPECIFIC_NAME", routine_type AS "ROUTINE_TYPE", routine_name AS "ROUTINE_NAME", type_udt_name AS "DTD_IDENTIFIER"
FROM information_schema.routines
WHERE routine_schema = current_schema()' . (connection()->flavor == 'cockroach' ? '' : "
AND substring(specific_name, '[0-9]+\$')::oid NOT IN (SELECT objid FROM pg_catalog.pg_depend WHERE classid = 'pg_proc'::regclass AND deptype = 'e')") . '
ORDER BY SPECIFIC_NAME'); // 'e' - functions created by extensions
	}

	function routine_languages(): array {
		$return = array();
		foreach (get_vals("SELECT LOWER(lanname) FROM pg_catalog.pg_language") as $language) {
			$return[$language] = (preg_match('~sql$~', $language) ? "pgsql" : "txt"); // we don't ship the highlighters of the other languages, e.g. plperl or c
		}
		return $return;
	}

	function routine_options(string $routine): array {
		// CockroachDB doesn't support PARALLEL and stores SECURITY DEFINER without reporting it in pg_proc.prosecdef, offering it would silently reset it
		$cockroach = (connection()->flavor == 'cockroach');
		$security = ($cockroach ? array() : array("SECURITY" => array("SECURITY INVOKER", "SECURITY DEFINER")));
		if ($routine == "PROCEDURE") {
			return $security; // a procedure accepts no other characteristic
		}
		return array(
			"VOLATILITY" => array("VOLATILE", "STABLE", "IMMUTABLE"),
			"NULL_INPUT" => array("CALLED ON NULL INPUT", "RETURNS NULL ON NULL INPUT"),
		) + $security + ($cockroach ? array() : array(
			"PARALLEL" => array("PARALLEL UNSAFE", "PARALLEL RESTRICTED", "PARALLEL SAFE"),
		));
	}

	function routine_id(string $name, array $row): string {
		$return = array();
		foreach ($row["fields"] as $field) {
			$length = $field["length"];
			$return[] = $field["type"] . ($length ? "($length)" : "");
		}
		return idf_escape($name) . "(" . implode(", ", $return) . ")";
	}

	function last_id($result): string {
		$row = (is_object($result) ? $result->fetch_row() : array());
		return ($row ? $row[0] : 0);
	}

	function explain(Db $connection, string $query) {
		return $connection->query("EXPLAIN $query");
	}

	function found_rows(array $table_status, array $where) {
		if (preg_match("~ rows=([0-9]+)~", get_val("EXPLAIN SELECT * FROM " . idf_escape($table_status["Name"]) . ($where ? " WHERE " . implode(" AND ", $where) : "")), $regs)) {
			return $regs[1];
		}
	}

	function types(bool $extensions = false): array {
		$cockroach = connection()->flavor == 'cockroach';
		// 'b' - base, 'c' - composite, 'd' - domain, 'e' - enum, 'r' - range; 'p' pseudo-types and 'm' multiranges are not created on their own
		$kinds = ($cockroach ? "'e'" : "'b','c','d','e'" . (min_version(9.2) ? ",'r'" : ""));
		return get_key_vals(
			"SELECT t.oid, t.typname
FROM pg_type t
WHERE t.typnamespace = " . driver()->nsOid . "
AND t.typtype IN ($kinds)" . ($cockroach ? "
AND t.typelem = 0" : "
AND (t.typrelid = 0 OR (SELECT c.relkind FROM pg_class c WHERE c.oid = t.typrelid) = 'c')" // pg_type contains also the row type of every table, view and sequence
				. "
AND NOT EXISTS (SELECT 1 FROM pg_type e WHERE e.typarray = t.oid)" // types created automatically for arrays
				. ($extensions ? '' : "
AND t.oid NOT IN (SELECT objid FROM pg_catalog.pg_depend WHERE classid = 'pg_type'::regclass AND deptype = 'e')")) // 'e' - types created by extensions
			. "
ORDER BY t.typname"
		);
	}

	function type_values(int $id): string {
		// to get values from type string: unnest(enum_range(NULL::"$type"))
		$enums = get_vals("SELECT enumlabel FROM pg_enum WHERE enumtypid = $id ORDER BY enumsortorder");
		return ($enums ? "'" . implode("', '", array_map('addslashes', $enums)) . "'" : "");
	}

	/** Get SQL expression returning the name of a collation if it's not the one defined by the type
	* @param string $oid SQL expression with the collation OID
	*/
	function collation_name(string $oid): string {
		return (min_version(9.1) ? "(SELECT collname FROM pg_collation WHERE oid = $oid AND collname != 'default')" : "NULL");
	}

	function type_definition(int $id): array {
		$type = first(get_rows("SELECT typtype, typisdefined::int AS defined, typrelid FROM pg_type WHERE oid = $id"));
		$return = array("kind" => ($type ? $type["typtype"] : ""), "definition" => "");
		if (!$type || !$type["defined"]) { // shell type created by CREATE TYPE without options
			return $return;
		}
		switch ($return["kind"]) {
			case 'e':
				$values = get_vals("SELECT enumlabel FROM pg_enum WHERE enumtypid = $id ORDER BY enumsortorder");
				$return["definition"] = "AS ENUM (" . implode(", ", array_map('Adminer\q', $values)) . ")";
				break;

			case 'c':
				$columns = array();
				foreach (
					get_rows("SELECT attname, format_type(atttypid, atttypmod) AS full_type, " . collation_name("attcollation") . " AS collation
FROM pg_attribute
WHERE attrelid = $type[typrelid] AND attnum > 0 AND NOT attisdropped
ORDER BY attnum") as $row
				) {
					$columns[] = idf_escape($row["attname"]) . " $row[full_type]" . ($row["collation"] ? " COLLATE " . idf_escape($row["collation"]) : "");
				}
				$return["definition"] = "AS (\n\t" . implode(",\n\t", $columns) . "\n)";
				break;

			case 'd':
				$domain = first(get_rows("SELECT format_type(typbasetype, typtypmod) AS base, typnotnull::int AS notnull, typdefault, " . collation_name("typcollation") . " AS collation
FROM pg_type WHERE oid = $id"));
				$return["definition"] = "AS $domain[base]"
					. ($domain["collation"] ? " COLLATE " . idf_escape($domain["collation"]) : "")
					. ($domain["typdefault"] != "" ? " DEFAULT $domain[typdefault]" : "") // typdefault is an SQL expression
					. ($domain["notnull"] ? " NOT NULL" : "")
				;
				// 'n' - NOT NULL constraint created since PostgreSQL 17, it's already covered by typnotnull
				foreach (get_rows("SELECT conname, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contypid = $id AND contype != 'n' ORDER BY conname") as $row) {
					$return["definition"] .= " CONSTRAINT " . idf_escape($row["conname"]) . " $row[definition]"; // definition is CHECK (...)
				}
				break;

			case 'r':
				$range = first(get_rows("SELECT format_type(rngsubtype, NULL) AS subtype,
(SELECT opcname FROM pg_opclass WHERE oid = rngsubopc) AS subtype_opclass,
" . collation_name("rngcollation") . " AS collation,
NULLIF(rngcanonical, 0)::regproc::text AS canonical,
NULLIF(rngsubdiff, 0)::regproc::text AS subtype_diff" . (min_version(14) ? ",
(SELECT typname FROM pg_type WHERE oid = rngmultitypid) AS multirange_type_name" : "") . "
FROM pg_range WHERE rngtypid = $id"));
				$options = array();
				foreach (array("subtype" => 0, "subtype_opclass" => 1, "collation" => 1, "canonical" => 0, "subtype_diff" => 0, "multirange_type_name" => 1) as $key => $escape) {
					if ($range[$key] != "") {
						$options[] = strtoupper($key) . " = " . ($escape ? idf_escape($range[$key]) : $range[$key]);
					}
				}
				$return["definition"] = "AS RANGE (" . implode(", ", $options) . ")";
		}
		//! 'b' - base types, they are created only by a superuser so they are usually a part of an extension
		return $return;
	}

	function schemas(): array {
		return get_vals("SELECT nspname FROM pg_namespace ORDER BY nspname");
	}

	function get_schema(): string {
		if ($_GET["ns"] != "") {
			return $_GET["ns"]; // set_schema() keeps it
		}
		return (string) get_val("SELECT current_schema()"); // NULL if no schema in search_path exists or is visible
	}

	function set_schema(string $schema, ?Db $connection2 = null): bool {
		$_GET["ns"] = $schema;
		// SET search_path accepts a schema which doesn't exist
		$return = get_val("SELECT set_config('search_path', " . q(idf_escape($schema)) . ", false) FROM pg_namespace WHERE nspname = " . q($schema), 0, $connection2);
		driver()->setUserTypes(types(true)); //! get types from current_schemas('t')
		return !!$return;
	}

	function schema_comment(string $schema): string {
		return (string) get_val("SELECT obj_description(oid, 'pg_namespace') FROM pg_namespace WHERE nspname = " . q($schema));
	}

	function set_schema_comment(string $schema, string $comment): bool {
		return !!queries("COMMENT ON SCHEMA " . idf_escape($schema) . " IS " . q($comment)); // an empty comment removes it
	}

	/** Get SQL commands dropping all exported tables and views
	* @param TableStatus[] $tables
	*/
	function drop_sql(array $tables): string {
		$return = "";
		foreach (drop_kinds($tables) as $kind => $names) {
			$return .= "DROP $kind IF EXISTS " . implode(", ", $names) . ";\n";
		}
		return ($return ? "$return\n" : "");
	}

	// create_sql() produces CREATE TABLE without FK CONSTRAINTs
	// foreign_keys_sql() produces all FK CONSTRAINTs as ALTER TABLE ... ADD CONSTRAINT
	// so that all FKs can be added after all tables have been created, avoiding any need to reorder CREATE TABLE statements in order of their FK dependencies
	function foreign_keys_sql(string $table): string {
		$return = "";

		$fkeys = foreign_keys($table);
		ksort($fkeys);
		// a partition gets the keys of its parent and a key referencing a partitioned table has a clone for each partition
		$cloned = (min_version(11) ? array_flip(get_vals("SELECT conname FROM pg_constraint WHERE conrelid = " . driver()->tableOid($table) . " AND contype = 'f' AND conparentid != 0")) : array());
		$only = (driver()->partitionsInfo($table) ? "" : "ONLY "); // a partitioned table rejects ONLY

		foreach (array_diff_key($fkeys, $cloned) as $fkey_name => $fkey) {
			// the definition names the target table in another schema with the schema
			$return .= "ALTER TABLE $only" . table($table) . " ADD CONSTRAINT " . idf_escape($fkey_name) . " "
				. preg_replace_callback('~( REFERENCES )([^(.]+)\(~', function (array $match): string {
					return $match[1] . table(idf_unescape($match[2])) . "(";
				}, $fkey["definition"]) . ";\n";
		}

		return ($return ? "$return\n" : $return);
	}

	/** Get commands creating indexes of a table or a materialized view
	* @param string $primary index which is already a part of CREATE TABLE
	* @return string starts with an empty line before each command
	*/
	function indexes_sql(string $table, string $primary = ""): string {
		$return = "";
		// pg_get_indexdef() always qualifies the table by the schema, quote_ident() quotes the same way
		$query = "SELECT indexdef, quote_ident(schemaname) || '.' || quote_ident(tablename) AS qualified, quote_ident(current_database()) AS db
FROM pg_catalog.pg_indexes
WHERE schemaname = current_schema() AND tablename = " . q($table) . ($primary != "" ? " AND indexname != " . q($primary) : "") . (min_version(11) ? "
AND NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = (quote_ident(schemaname) || '.' || quote_ident(indexname))::regclass)" : ""); // a partition gets the indexes of its parent
		foreach (get_rows($query, null, "-- ") as $row) {
			// CockroachDB qualifies also by the database, the leading space matches also ON ONLY in a partitioned table
			$return .= "\n\n" . str_replace(array(" $row[db].$row[qualified] USING ", " $row[qualified] USING "), " " . table($table) . " USING ", $row["indexdef"]) . ";";
		}
		return $return;
	}

	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$return_parts = array();
		$sequences = array();
		$sequences_owned = array(); // ALTER SEQUENCE commands linking the sequences to their columns
		$sequence_values = array(); // sequences whose value is restored after the table is created

		$status = table_status1($table);
		if (is_view($status)) {
			$view = view($table);
			// Engine is 'view' or 'materialized view', only a materialized view can have indexes
			$create = "CREATE " . strtoupper($status["Engine"]) . " " . table($table) . " AS " . rtrim($view["select"], ";") . ";";
			return rtrim($create . indexes_sql($table), ';');
		}
		$fields = fields($table);

		if (count($status) < 2 || empty($fields)) {
			return "";
		}

		// comments for table & fields
		$comments = ($status['Comment'] ? "\n\nCOMMENT ON TABLE " . table($status['Name']) . " IS " . q($status['Comment']) . ";" : "");
		foreach ($fields as $field_name => $field) {
			if ($field['comment']) {
				$comments .= "\n\nCOMMENT ON COLUMN " . table($status['Name']) . "." . idf_escape($field_name) . " IS " . q($field['comment']) . ";";
			}
		}

		$partition = driver()->partitionsInfo($status['Name']);
		$partition_by = ($partition ? "\nPARTITION BY $partition[partition_by]($partition[partition])" : "");

		if ($status['partition_of'] != "") {
			// the columns, defaults, primary key, inherited checks, indexes and triggers come from the parent
			$table_oid = driver()->tableOid($table);
			$checks = get_vals("SELECT 'CONSTRAINT ' || quote_ident(conname) || ' ' || pg_get_constraintdef(oid)
FROM pg_constraint
WHERE conrelid = $table_oid AND contype = 'c' AND conislocal
ORDER BY conname");
			$return = "CREATE TABLE " . table($status['Name']) . " PARTITION OF " . table($status['partition_of'])
				. ($checks ? " (\n    " . implode(",\n    ", $checks) . "\n)" : "")
				. " " . get_val("SELECT pg_get_expr(relpartbound, oid) FROM pg_class WHERE oid = $table_oid") // FOR VALUES ... or DEFAULT
				. "$partition_by;$comments" . indexes_sql($table)
			;
			return rtrim($return, ';');
		}

		$return = "CREATE TABLE " . table($status['Name']) . " (\n    ";
		$table_literal = q(table($status['Name'])); // the table name as expected by pg_get_serial_sequence()

		// fields' definitions
		foreach ($fields as $field) {
			$serial_sequence = "";
			if ($field['default'] == "nextval('$status[Name]_$field[field]_seq')") {
				$serial_sequence = table("$status[Name]_$field[field]_seq"); // the serial type re-creates it under the same name
				$field['default'] = null;
				$field['full_type'] = preg_replace('~int(eger)?~', 'serial', $field['full_type']);
			}

			$part = idf_escape($field['field']) . ' ' . full_type_sql($field)
				. preg_replace_callback('~(nextval\(\')([^.\']+)\'~', function (array $match): string {
					return $match[1] . str_replace("'", "''", table(idf_unescape($match[2]))) . "'"; // a sequence in another schema contains the dot
				}, default_value($field))
				. ($field['null'] ? "" : " NOT NULL");
			$return_parts[] = $part;

			// sequences for fields
			if (preg_match('~nextval\(\'([^\']+)\'\)~', $field['default'], $matches)) {
				$sequence_name = $matches[1];
				$sq = first(get_rows((min_version(10)
					? "SELECT *, cache_size AS cache_value FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = " . q(idf_unescape($sequence_name))
					: "SELECT * FROM $sequence_name"
				), null, "-- "));
				$sequence = table(idf_unescape($sequence_name));
				$sequences[] = ($style == "DROP+CREATE" ? "DROP SEQUENCE IF EXISTS $sequence;\n" : "")
					. "CREATE SEQUENCE $sequence INCREMENT $sq[increment_by] MINVALUE $sq[min_value] MAXVALUE $sq[max_value]"
					. " CACHE $sq[cache_value];"
				;
				if (get_val("SELECT pg_get_serial_sequence($table_literal, " . q($field['field']) . ")")) {
					// the sequence is owned by the column but CREATE SEQUENCE can't say it before the table is created
					$sequences_owned[] = "\n\nALTER SEQUENCE $sequence OWNED BY " . table($status['Name']) . "." . idf_escape($field['field']) . ";";
				}
				if ($auto_increment) {
					$sequence_values[] = $sequence;
				}
			} elseif ($auto_increment && $field['auto_increment']) {
				// the sequence of a serial or identity column is created by CREATE TABLE
				// a column can own more sequences than the one in its default so pg_get_serial_sequence() is used only without a default
				// pg_get_serial_sequence() always qualifies the name, regclass qualifies it only outside search_path which is the exported schema
				$sequence = ($serial_sequence ? "" : get_val("SELECT pg_get_serial_sequence($table_literal, " . q($field['field']) . ")::regclass"));
				$sequence_values[] = ($sequence ? table(idf_unescape($sequence)) : $serial_sequence);
			}
		}

		// adding sequences before table definition
		if (!empty($sequences)) {
			$return = implode("\n\n", $sequences) . "\n\n$return";
		}

		$primary = "";
		foreach (indexes($table) as $index_name => $index) {
			if ($index['type'] == 'PRIMARY') {
				$primary = $index_name;
				$return_parts[] = "CONSTRAINT " . idf_escape($index_name) . " PRIMARY KEY (" . implode(', ', array_map('Adminer\idf_escape', $index['columns'])) . ")";
			}
		}

		foreach (driver()->checkConstraints($table) as $conname => $consrc) {
			$return_parts[] = "CONSTRAINT " . idf_escape($conname) . " CHECK ($consrc)";
		}
		$return .= implode(",\n    ", $return_parts) . "\n)";

		$return .= $partition_by;
		$return .= (min_version(12) ? "" : "\nWITH (oids = " . ($status['Oid'] ? 'true' : 'false') . ")") . ";";
		$return .= implode($sequences_owned);
		$return .= $comments;
		$return .= indexes_sql($table, $primary);

		foreach (array_filter($sequence_values) as $sequence) {
			$sq = first(get_rows("SELECT last_value, is_called::int FROM $sequence", null, "-- "));
			if ($sq['is_called']) { // an unused sequence has nothing to restore
				// setval() in a DO block - a plain SELECT would print a result in the import, ALTER SEQUENCE RESTART would leave is_called false
				$return .= "\n\nDO \$\$ BEGIN PERFORM setval(" . q($sequence) . ", $sq[last_value]); END \$\$;";
			}
		}

		return rtrim($return, ';');
	}

	function truncate_sql(string $table): string {
		return "TRUNCATE " . table($table);
	}

	/** Get SQL command truncating all tables whose data is exported
	* @param list<string> $tables
	* @return string truncating the tables by a single command succeeds even if they reference each other, one by one it fails
	*/
	function truncate_all_sql(array $tables): string {
		return ($tables ? "TRUNCATE " . implode(", ", array_map('Adminer\table', $tables)) . ";\n\n" : "");
	}

	function trigger_sql(string $table): string {
		$status = table_status1($table);
		$return = "";
		// a partition gets the triggers of its parent, PostgreSQL < 13 marks them internal so that triggers() doesn't list them
		$cloned = (min_version(13) ? array_flip(get_vals("SELECT tgname FROM pg_trigger WHERE tgrelid = " . driver()->tableOid($table) . " AND tgparentid != 0")) : array());
		foreach (array_diff_key(triggers($table), $cloned) as $trg_id => $trg) {
			$trigger = trigger($trg_id, $status['Name']);
			$return .= "\nCREATE TRIGGER " . idf_escape($trigger['Trigger']) . " $trigger[Timing] $trigger[Event] ON "
				. table($status['Name']) . " $trigger[Type] $trigger[Statement];;\n";
		}
		return $return;
	}


	function use_sql(string $database, string $style = ""): string {
		$name = idf_escape($database);
		$return = "";
		if (preg_match('~CREATE~', $style)) {
			if ($style == "DROP+CREATE") {
				$return = "DROP DATABASE IF EXISTS $name;\n";
			}
			$return .= "CREATE DATABASE $name;\n"; //! get info from pg_database
		}
		return "$return\\connect $name";
	}

	/** Get SQL commands creating and selecting the exported schema
	* @param 'USE'|'DROP+CREATE'|'CREATE' $style
	*/
	function use_schema_sql(string $schema, string $style): string {
		$name = idf_escape($schema);
		$return = "";
		if (preg_match('~CREATE~', $style)) {
			if ($style == "DROP+CREATE") {
				$return = "DROP SCHEMA IF EXISTS $name CASCADE;\n";
			}
			$return .= "CREATE SCHEMA IF NOT EXISTS $name;\n"; // a new database contains the public schema
			$comment = schema_comment($schema);
			if ($comment != "") {
				$return .= "COMMENT ON SCHEMA $name IS " . q($comment) . ";\n";
			}
		}
		return $return . "SET search_path TO $name";
	}

	function show_variables(): array {
		return get_rows("SHOW ALL");
	}

	function process_list(): array {
		return get_rows("SELECT * FROM pg_stat_activity ORDER BY " . (min_version(9.2) ? "pid" : "procpid"));
	}

	function convert_field(array $field) {
		// a PostGIS geometry displays as hex encoded WKB; EWKT keeps the SRID unlike ST_AsText() and is accepted back by the geometry input, so unconvert_field() is not needed
		// the type is matched only unqualified - a qualified type means the extension is outside search_path where ST_AsEWKT() would not resolve either
		if (preg_match('~^(geometry|geography)$~', $field["type"]) && strpos($field["full_type"], "[") === false) {
			return "ST_AsEWKT(" . idf_escape($field["field"]) . ")";
		}
	}

	function unconvert_field(array $field, string $return): string {
		// a literal compared with a composite value would be an anonymous record: input of anonymous composite types is not implemented
		return ($field["composite"] ? "$return::" . full_type_sql($field) : $return);
	}

	function support(string $feature): bool {
		return preg_match('~^(check|columns|comment|database|drop_col|dump|descidx|fast_status|indexes|kill|partial_indexes|routine'
			. '|routine_default|scheme|sequence|sql|table|trigger|type|variables|view'
			. (min_version(9.3) ? '|materializedview' : '')
			. (min_version(11) ? '|procedure' : '')
			. (connection()->flavor == 'cockroach' ? '' : '|deferrable') // https://github.com/cockroachdb/cockroach/issues/31632
			. (connection()->flavor == 'cockroach' ? '' : '|transaction_ddl') // autocommit_before_ddl commits DDL in a transaction
			. (connection()->flavor == 'cockroach' || !min_version(9.1) ? '' : '|extension') // CockroachDB has no real rows in pg_extension
			. (connection()->flavor == 'cockroach' || !min_version(9.2) ? '' : '|concurrent_indexes') // CockroachDB ignores CONCURRENTLY, it always builds indexes online
			. (connection()->flavor == 'cockroach' ? '' : '|processlist') // https://github.com/cockroachdb/cockroach/issues/24745
			. ')$~', $feature)
		;
	}

	function kill_process(string $id) {
		return queries("SELECT pg_terminate_backend(" . number($id) . ")");
	}

	function max_connections(): string {
		return get_val("SHOW max_connections");
	}
}

?>
<?php
add_driver("sqlite", "SQLite");

if (isset($_GET["sqlite"])) {
	define('Adminer\DRIVER', "sqlite");

	if (class_exists("SQLite3") && $_GET["ext"] != "pdo") {
		abstract class SqliteDb extends SqlDb {
			public $extension = "SQLite3";
			private $link;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$this->link = new \SQLite3($server["path"]);
				if (method_exists($this->link, 'setAuthorizer')) { // PHP 8.0+
					$this->link->setAuthorizer(array($this, 'authorize'));
				}
				$version = \SQLite3::version();
				$this->server_info = $version["versionString"];
				return '';
			}

			function query(string $query, bool $unbuffered = false) {
				$result = adminer()->executeQuery($query, function () use ($query) {
					return @$this->link->query($query);
				});
				$this->error = "";
				if (!$result) {
					$this->errno = $this->link->lastErrorCode();
					$this->error = $this->link->lastErrorMsg();
					return false;
				} elseif ($result->numColumns()) {
					return new Result($result);
				}
				$this->affected_rows = $this->link->changes();
				return true;
			}

			function quote(string $string): string {
				return (is_utf8($string)
					? "'" . $this->link->escapeString($string) . "'"
					: "x'" . bin2hex($string) . "'"
				);
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 0;

			function __construct($result) {
				$this->result = $result;
			}

			function fetch_assoc() {
				return $this->result->fetchArray(SQLITE3_ASSOC);
			}

			function fetch_row() {
				return $this->result->fetchArray(SQLITE3_NUM);
			}

			function fetch_field(): \stdClass {
				$types = array(1 => "integer", "real", "text", "blob", "null"); // SQLITE3_INTEGER, SQLITE3_FLOAT, SQLITE3_TEXT, SQLITE3_BLOB, SQLITE3_NULL
				$column = $this->offset++;
				return (object) array(
					"name" => $this->result->columnName($column),
					"native_type" => $types[$this->result->columnType($column)],
				);
			}
		}

	} elseif (extension_loaded("pdo_sqlite")) {
		abstract class SqliteDb extends PdoDb {
			public $extension = "PDO_SQLite";

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$return = $this->dsn(DRIVER . ":" . $server["path"], "", "", array(), (class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite' : 'PDO'));
				if (!$return && method_exists($this->pdo, 'setAuthorizer')) { // PHP 8.5+
					$this->pdo->setAuthorizer(array($this, 'authorize'));
				}
				return $return;
			}

			function quote(string $string): string {
				return (is_utf8($string)
					? parent::quote($string)
					: "x'" . bin2hex($string) . "'" // PDO::quote() mangles binary data
				);
			}

			function store_result($result = null) {
				$affected_rows = $this->affected_rows;
				$return = parent::store_result($result);
				if (!$result && $return === true) {
					$this->affected_rows = $affected_rows; // counted by query(), PDO_SQLite runs only one statement
				}
				return $return;
			}
		}

	}

	if (class_exists('Adminer\SqliteDb')) {
		class Db extends SqliteDb {
			private $attaching = false;
			private $total_changes = 0; // total_changes() after the last statement reporting affected rows

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				parent::attach($server, $username, $password);
				$this->total_changes = 0; // counted per connection
				$this->query("PRAGMA foreign_keys = 1");
				$this->query("PRAGMA busy_timeout = 500");
				return '';
			}

			function query(string $query, bool $unbuffered = false) {
				$return = parent::query($query, $unbuffered);
				if ($this->affected_rows) {
					// SQLite reports the count of the last INSERT, UPDATE or DELETE also after other statements, e.g. DROP TABLE
					$result = parent::query("SELECT total_changes()");
					$row = ($result ? $result->fetch_row() : false);
					if ($row) {
						if ($row[0] == $this->total_changes) {
							$this->affected_rows = 0;
						}
						$this->total_changes = $row[0];
					}
				}
				return $return;
			}

			function select_db(string $filename): bool {
				if (preg_match('~^file:~', $filename) && !check_sqlite_name($filename)) {
					return false;
				}
				$query = "ATTACH " . $this->quote(preg_match("~(^[/\\\\]|:)~", $filename) ? $filename : dirname($_SERVER["SCRIPT_FILENAME"]) . "/$filename") . " AS a";
				$this->attaching = true;
				$attached = is_readable(file_from_uri($filename)) && $this->query($query);
				$this->attaching = false;
				if ($attached) {
					return !self::attach(server_parts(array("path" => $filename)), '', '');
				}
				return false;
			}

			/** Deny attaching a file, also used by VACUUM INTO */
			function authorize(int $action, ?string $arg1): int {
				// 24 - SQLITE_ATTACH, '' is a temporary database used also by VACUUM
				return ($action != 24 || $arg1 === '' || $this->attaching ? 0 : 1); // SQLITE_OK, SQLITE_DENY
			}
		}
	}



	class Driver extends SqlDriver {
		static $extensions = array("SQLite3", "PDO_SQLite");
		static $jush = "sqlite";
		static $passwords = false;

		static $serverFile = true; // the server name is not used, the file is selected as the database

		protected $types = array(array("integer" => 0, "real" => 0, "numeric" => 0, "text" => 0, "blob" => 0));

		public $insertFunctions = array(
			"date" => "current_date",
			"time" => "current_timestamp",
		);
		public $editFunctions = array( // the declared types by their affinity
			"^(?!.*(char|clob|text|blob))." => "+/-",
			"char|clob|text" => "||",
		);

		public $fulltextOperator = "MATCH";
		public $functions = array("hex", "length", "lower", "round", "unixepoch", "upper");
		public $grouping = array("avg", "count", "count distinct", "group_concat", "max", "min", "sum");

		function operators(?array $tableStatus): array {
			$return = array("=", "<", ">", "<=", ">=", "!=", "&", "LIKE", "LIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT IN", "IS NOT NULL"); // REGEXP can be user defined function
			if (preg_match('~^fts\d+$~i', (string) idx($tableStatus, "Engine"))) { // table_status() puts the module of a virtual table in Engine
				$return[] = "MATCH"; // FTS accepts it on a single column and on the whole table
			}
			$return[] = "SQL";
			return $return;
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			return parent::connect(":memory:", "", ""); // the password is refused by Adminer::login()
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			if (min_version(3.31, 0, $connection)) {
				$this->generated = array("STORED", "VIRTUAL");
			}
			if (min_version(3.37, 0, $connection)) {
				$this->types[0]["any"] = 0;
			}
		}

		function structuredTypes(): array {
			return array_keys($this->types[0]);
		}

		function quoteBinary(string $s): string {
			return "x" . q(bin2hex($s));
		}

		function typeName(\stdClass $field): string {
			// PDO_SQLite reports the declared type of the column in sqlite:decl_type, the expressions only the PHP type of the value
			$return = strtolower(idx((array) $field, 'sqlite:decl_type', parent::typeName($field)));
			return idx(array("string" => "text", "double" => "real"), $return, $return);
		}

		function engines(): array {
			$return = array("table");
			if (min_version("3.8.2")) {
				if (min_version(3.37)) {
					$return[] = "STRICT";
					$return[] = "STRICT, WITHOUT ROWID";
				}
				$return[] = "WITHOUT ROWID";
			}
			return $return;
		}

		/** Check whether the table is a virtual table
		* @param TableStatus $table_status
		*/
		private function isVirtual(array $table_status): bool {
			$engine = $table_status["Engine"]; // table_status() puts the module of a virtual table there
			return $engine != "" && !in_array($engine, array_merge(array("view"), $this->engines()));
		}

		function quoteStart(): string {
			return "[`[]|" . parent::quoteStart();
		}

		function quoteEnd(string $start): string {
			return ($start == '[' ? ']' : parent::quoteEnd($start));
		}

		function supportsIndex(array $table_status): bool {
			return !is_view($table_status) && !$this->isVirtual($table_status); // CREATE INDEX is rejected on a virtual table
		}

		function supportsAlterIndex(array $table_status): bool {
			return $this->supportsIndex($table_status);
		}

		function supportsAlterTable(array $tableStatus): bool {
			return !$this->isVirtual($tableStatus); // a virtual table can be only renamed and dropped
		}

		function shadowTables(string $table): array {
			$return = array();
			if (min_version(3.37)) {
				foreach (get_vals("SELECT name FROM pragma_table_list WHERE schema = 'main' AND type = 'shadow' ORDER BY name") as $name) {
					// a shadow table is named after the virtual table using it and a single word, e.g. posts_fts_data
					if (preg_match('(^' . preg_quote($table) . '_[^_]*$)', $name)) {
						$return[] = array("table" => $name, "ns" => "");
					}
				}
			}
			return $return;
		}

		function fulltextSql(string $name, array $index, string $query, bool $boolean): string {
			return idf_escape($name) . " MATCH " . q($query); // the index is named after the FTS table
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$values = array();
			foreach ($rows as $set) {
				$values[] = "(" . implode(", ", $set) . ")";
			}
			return queries("REPLACE INTO " . table($table) . " (" . implode(", ", array_keys(reset($rows))) . ") VALUES\n" . implode(",\n", $values));
		}

		function tableHelp(string $name, bool $is_view = false) {
			if (preg_match('~^sqlite_(seq|stat.)~', $name, $match)) {
				return "fileformat2.html#$match[1]tab";
			}
			if (preg_match('~^sqlite(_temp)?_(master|schema)$~', $name)) {
				return "schematab.html";
			}
		}

		function checkConstraints(string $table): array {
			//! could be inside a comment
			$create = get_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . q($table), 0, $this->conn);
			preg_match_all('~\s(?:CONSTRAINT\s+("(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^]]*]|\S+)\s+)?CHECK\s*(\(((?>[^()]+)|(?2))*\))~', $create, $matches, PREG_SET_ORDER);
			$return = array();
			foreach ($matches as $match) {
				$clause = trim(substr($match[2], 1, -1));
				$return[$match[1] != "" ? idf_unescape($match[1]) : $clause] = $clause; // unnamed checks are identified by their clause
			}
			return $return;
		}

		function allFields(): array {
			$return = array();
			if (min_version(3.16)) { // table-valued pragma functions, they get all columns in a single query
				$rows = get_rows('SELECT m.name AS tab, p.name AS field, p.type, p."notnull", p.pk AS ' . idf_escape("primary") . "
FROM sqlite_master m, pragma_table_" . (min_version(3.31) ? "x" : "") . "info(m.name) p
WHERE m.type IN ('table', 'view')" . (min_version(3.31) ? "
AND p.hidden != 1" : "") . (min_version(3.37) ? "
AND m.name NOT IN (SELECT name FROM pragma_table_list WHERE type = 'shadow')" : "") . "
ORDER BY (m.name LIKE 'sqlite_%'), m.name, p.cid", $this->conn);
				foreach ($rows as $row) {
					$row["type"] = type_affinity($row["type"]);
					$row["null"] = !$row["notnull"];
					$return[$row["tab"]][] = $row;
				}
			} else {
				$return = parent::allFields();
			}
			return $return;
		}
	}



	function idf_escape(string $idf): string {
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table(string $idf): string {
		return idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		return array();
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return (preg_match('~^INTO~', $query) || get_val("SELECT sqlite_compileoption_used('ENABLE_UPDATE_DELETE_LIMIT')")
			? limit($query, $where, 1, 0, $separator)
			: " $query WHERE rowid = (SELECT rowid FROM " . table($table) . $where . $separator . "LIMIT 1)" //! use primary key in tables with WITHOUT rowid
		);
	}

	function db_collation(string $db, array $collations): string {
		return get_val("PRAGMA encoding"); // there is no database list so $db == DB
	}

	function logged_user(): string {
		return get_current_user(); // should return effective user
	}

	/** Get the module of a virtual table, empty string for a regular table */
	function virtual_module(string $sql): string {
		return (preg_match('~^CREATE\s+VIRTUAL\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:"[^"]*+"|`[^`]*+`|\[[^\]]*+\]|[^\s(]+)\s+USING\s+([a-z0-9_]+)~i', $sql, $match) ? $match[1] : "");
	}

	/** Get the comments of a table and its columns written as -- on the line of the opening parenthesis and after the column definitions
	* @return string[] ["" => table comment, column name => comment]
	*/
	function parse_comments(string $sql): array {
		$return = array();
		if (virtual_module($sql) != "") {
			return $return;
		}
		preg_match_all('~\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^]]*]|--[^\n]*|/\*.*?\*/|[(),\n]|[^-/\'"`[(),\n]+|[-/]~s', $sql, $matches);
		$depth = 0;
		$names = array(); // name of each definition, false before its first token, null for a table constraint
		$last = ""; // the last token on this line: "(" opening the definitions, "," or "" for anything else
		$newline = true;
		foreach ($matches[0] as $token) {
			if (preg_match('~^--~', $token)) {
				if ($depth == 1 && !$newline) { // a comment on its own line describes nothing
					$name = ($last == "(" ? "" : ($last == "," ? idx($names, count($names) - 2) : end($names)));
					if (is_string($name)) {
						$return[$name] = trim(substr($token, 2));
					}
				}
			} elseif ($token == "\n") {
				$newline = true;
			} elseif (trim($token) != "" && !preg_match('~^/\*~', $token)) {
				$newline = false;
				$last = ($depth == 1 && $token == "," ? "," : ($depth == 0 && $token == "(" ? "(" : ""));
				if ($last) {
					$names[] = false;
				} elseif ($depth == 1 && end($names) === false && $token != "(" && $token != ")") {
					$quoted = preg_match('~^[\'"`[]~', $token);
					$word = ($quoted ? idf_unescape($token) : preg_replace('~\s.*~s', '', trim($token)));
					$names[count($names) - 1] = ($quoted || !preg_match('~^(CONSTRAINT|PRIMARY|UNIQUE|CHECK|FOREIGN)$~i', $word) ? $word : null);
				}
				$depth += ($token == "(" ? 1 : ($token == ")" ? -1 : 0));
			}
		}
		return $return;
	}

	function tables_list(): array {
		// the shadow tables of virtual tables are listed only by table_status()
		return get_key_vals("SELECT name, type FROM sqlite_master WHERE type IN ('table', 'view')"
			. (min_version(3.37) ? " AND name NOT IN (SELECT name FROM pragma_table_list WHERE type = 'shadow')" : "") . "
ORDER BY (name LIKE 'sqlite_%'), name");
	}

	function count_tables(array $databases): array {
		return array();
	}

	/** Get sizes of the whole database
	* @return array<string, int> [$key => $bytes] with keys of table_status()
	*/
	function db_status(): array {
		// sizes of single tables are available only through the dbstat virtual table which reads all pages
		$page_size = get_val("PRAGMA page_size");
		$free = get_val("PRAGMA freelist_count") * $page_size;
		return array(
			"Data_length" => get_val("PRAGMA page_count") * $page_size - $free,
			"Index_length" => 0, // pages of tables and indexes are counted together
			"Data_free" => $free,
		);
	}

	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$rows = array();
		if (!$fast && $name == "") {
			connection()->query("PRAGMA optimize = 0x10002"); // update sqlite_stat1; the 0x10000 bit (all tables, not only queried ones) works since SQLite 3.46
			$rows = get_key_vals("SELECT tbl, MAX(CAST(stat AS integer)) FROM sqlite_stat1 GROUP BY tbl");
		}
		foreach (
			get_rows(
				"SELECT name AS Name, type AS Engine, sql, 'rowid' AS Oid, '' AS Auto_increment"
				. (min_version(3.37) ? ", name IN (SELECT name FROM pragma_table_list WHERE type = 'shadow') AS dependent" : "")
				. " FROM sqlite_master WHERE type IN ('table', 'view') "
				. ($name != "" ? "AND name = " . q($name) : "ORDER BY (name LIKE 'sqlite_%'), name")
			) as $row
		) {
			if ($row["Engine"] == "table") {
				$sql = preg_replace('~(?:\s|--[^\n]*|/\*.*?\*/)+$~s', '', $row["sql"]); // the definition can end with a comment
				$suffix = preg_replace('~.*\)~s', '', $sql); // table options are after the last parenthesis
				$row["Engine"] = virtual_module($row["sql"]) ?: (implode(", ", array_filter(array(
					(preg_match('~\bSTRICT\b~i', $suffix) ? "STRICT" : 0),
					(preg_match('~\bWITHOUT\s+ROWID\b~i', $suffix) ? "WITHOUT ROWID" : 0),
				))) ?: "table");
				$row["Comment"] = idx(parse_comments($row["sql"]), "", "");
			}
			unset($row["sql"]);
			$row["Rows"] = idx($rows, $row["Name"], 0);
			$return[$row["Name"]] = $row;
		}
		if (!$fast) {
			foreach (get_rows("SELECT * FROM sqlite_sequence" . ($name != "" ? " WHERE name = " . q($name) : ""), null, "") as $row) {
				$return[$row["name"]]["Auto_increment"] = $row["seq"];
			}
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return $table_status["Engine"] == "view";
	}

	function fk_support(array $table_status): bool {
		return !get_val("SELECT sqlite_compileoption_used('OMIT_FOREIGN_KEY')");
	}

	/** Get the type affinity of a declared column type */
	function type_affinity(string $type): string {
		$type = strtolower($type);
		return (preg_match('~int~i', $type) ? "integer"
			: (preg_match('~char|clob|text~i', $type) ? "text"
			: (preg_match('~blob~i', $type) ? "blob"
			: (preg_match('~real|floa|doub~i', $type) ? "real"
			: (preg_match('~any~i', $type) ? "any"
			: "numeric"
		)))));
	}

	function fields(string $table): array {
		$return = array();
		$sql = get_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . q($table));
		$privileges = array("select" => 1, "where" => 1, "order" => 1);
		if (!preg_match('~^sqlite(_temp)?_(master|schema)$~', $table)) {
			$privileges += array("insert" => 1, "update" => 1);
		}
		$fts = preg_match('~^fts\d+$~i', virtual_module($sql)); // FTS declares the columns without a type but stores strings
		$comments = parse_comments($sql);
		foreach (get_rows("PRAGMA table_" . (min_version(3.31) ? "x" : "") . "info(" . table($table) . ")") as $row) {
			if ($row["hidden"] == 1) { // the columns of a virtual table usable only in a condition; generated columns have 2 and 3
				continue;
			}
			$name = $row["name"];
			$type = strtolower($row["type"]);
			$default = $row["dflt_value"];
			// the declared type, e.g. varchar(100), is kept by the alter form; a column without a type has the numeric affinity
			preg_match('~^(.+?)\s*(?:\((.*)\))?$~s', $type, $parts);
			$quoted = preg_match("~^'(?:[^']|'')*'$~", $default);
			$return[$name] = array(
				"field" => $name,
				"type" => ($fts ? "text" : ($parts ? $parts[1] : type_affinity($type))),
				"full_type" => $type,
				"length" => ($fts ? "" : idx($parts, 2, "")),
				"default" => ($quoted ? idf_unescape($default) : ($default == "NULL" ? null : $default)),
				"default_sql" => ($default !== null && !$quoted && $default != "NULL" && !is_numeric($default)), // the pragma returns expressions without parentheses
				"null" => !$row["notnull"],
				"privileges" => $privileges,
				"primary" => $row["pk"],
				"comment" => idx($comments, $name, ""),
			);
			if ($row["pk"] && preg_match('~\bAUTOINCREMENT\b~i', $sql)) {
				$return[$name]["auto_increment"] = true;
			}
		}
		$idf = '[(,]\s*(("[^"]*+")+|[a-z0-9_]+)'; // column name at the beginning of a column definition
		$rest = '(?:[^,()\']|\'[^\']*+\'|\([^)]*+\))*?'; // rest of the column definition, never crossing to the next column
		preg_match_all('~' . $idf . '\s+text\b' . $rest . 'COLLATE\s+(\'[^\']+\'|[a-z0-9_]+)~i', $sql, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			$name = idf_unescape($match[1]);
			if ($return[$name]) {
				$return[$name]["collation"] = trim($match[3], "'");
			}
		}
		preg_match_all('~' . $idf . '\s' . $rest . 'GENERATED\s+ALWAYS\s+AS\s*\((.+?)\)\s+(STORED|VIRTUAL)~i', $sql, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			$name = idf_unescape($match[1]);
			if ($return[$name]) {
				$return[$name]["default"] = $match[3];
				$return[$name]["generated"] = strtoupper($match[4]);
			}
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$connection2 = connection($connection2);
		$return = array();
		$sql = get_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . q($table), 0, $connection2);
		if (preg_match('~^fts\d+$~i', virtual_module($sql))) {
			// the index is named after the table because the column of this name searches all columns at once
			return array($table => array("type" => "FULLTEXT", "columns" => array_keys(fields($table)), "lengths" => array(), "descs" => array()));
		}
		if (preg_match('~\bPRIMARY\s+KEY\s*\((([^)"]+|"[^"]*"|`[^`]*`)++)~i', $sql, $match)) {
			$return[""] = array("type" => "PRIMARY", "columns" => array(), "lengths" => array(), "descs" => array());
			preg_match_all('~((("[^"]*+")+|(?:`[^`]*+`)+)|(\S+))(\s+(ASC|DESC))?(,\s*|$)~i', $match[1], $matches, PREG_SET_ORDER);
			foreach ($matches as $match) {
				$return[""]["columns"][] = idf_unescape($match[2]) . $match[4];
				$return[""]["descs"][] = (preg_match('~DESC~i', $match[5]) ? '1' : null);
			}
		}
		if (!$return) {
			foreach (get_rows("PRAGMA table_info(" . table($table) . ")", $connection2) as $row) {
				if ($row["pk"]) {
					$return[""] = array("type" => "PRIMARY", "columns" => array($row["name"]), "lengths" => array(), "descs" => array(null));
				}
			}
		}
		$sqls = get_key_vals("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = " . q($table), $connection2);
		foreach (get_rows("PRAGMA index_list(" . table($table) . ")", $connection2) as $row) {
			$name = $row["name"];
			$index = array("type" => ($row["unique"] ? "UNIQUE" : "INDEX"));
			$index["lengths"] = array();
			$index["descs"] = array();
			foreach (get_rows("PRAGMA index_info(" . idf_escape($name) . ")", $connection2) as $row1) {
				$index["columns"][] = $row1["name"];
				$index["descs"][] = null;
			}
			if (preg_match('~^CREATE( UNIQUE)? INDEX ' . preg_quote(idf_escape($name) . ' ON ' . idf_escape($table), '~') . ' \((.*)\)$~i', $sqls[$name], $regs)) {
				preg_match_all('/("[^"]*+")+( DESC)?/', $regs[2], $matches);
				foreach ($matches[2] as $key => $val) {
					if ($val) {
						$index["descs"][$key] = '1';
					}
				}
			}
			if (!$return[""] || $index["type"] != "UNIQUE" || $index["columns"] != $return[""]["columns"] || $index["descs"] != $return[""]["descs"] || !preg_match("~^sqlite_~", $name)) {
				$return[$name] = $index;
			}
		}
		return $return;
	}

	function foreign_keys(string $table): array {
		$return = array();
		foreach (get_rows("PRAGMA foreign_key_list(" . table($table) . ")") as $row) {
			$foreign_key = &$return[$row["id"]];
			if (!$foreign_key) {
				$foreign_key = $row;
			}
			$foreign_key["source"][] = $row["from"];
			$foreign_key["target"][] = $row["to"];
		}
		return $return;
	}

	function view(string $name): array {
		//! identifiers may be inside []
		// (?=\S) - all whitespace with U
		return array("select" => preg_replace('~^(?:[^`"[]+|`[^`]*`|"[^"]*")* AS\s+(?=\S)~iU', '', get_val("SELECT sql FROM sqlite_master WHERE type = 'view' AND name = " . q($name))));
	}

	function collations(): array {
		return (isset($_GET["create"]) ? get_vals("PRAGMA collation_list", 1) : array());
	}

	function information_schema(string $db, string $schema = ""): bool {
		return false;
	}

	function error(): string {
		return h(connection()->error);
	}

	function check_sqlite_name(string $name): bool {
		// avoid creating PHP files on unsecured servers
		$extensions = "db|sdb|sqlite";
		// PDO_SQLite opens file: as URI since PHP 8.1, SQLite decodes % in its path and ends it by ? or #
		$uri = (connection()->extension == "PDO_SQLite" && PHP_VERSION_ID >= 80100 ? "file:[^?#%\\0]+\\.($extensions)(\\?[^\\0]*)?|" : "");
		if (!preg_match("~^($uri(?!file:)[^\\0]*\\.($extensions))\\z~", $name)) {
			connection()->error = lang(43, str_replace("|", ", ", $extensions));
			return false;
		}
		return true;
	}

	/** Get the file path from a file: URI checked by check_sqlite_name() */
	function file_from_uri(string $name): string {
		// SQLite skips the authority and / before a Windows drive letter
		return (preg_match('~^file:(//[^/]*)?(/(?=[a-zA-Z]:))?([^?]*)~', $name, $match) ? $match[3] : $name);
	}

	function create_database(string $db, string $collation) {
		if (file_exists(file_from_uri($db))) {
			connection()->error = lang(44);
			return false;
		}
		if (!check_sqlite_name($db)) {
			return false;
		}
		try {
			$link = new Db();
			$link->attach(server_parts(array("path" => $db)), '', '');
		} catch (\Exception $ex) {
			connection()->error = $ex->getMessage();
			return false;
		}
		$link->query('PRAGMA encoding = "UTF-8"');
		$link->query('CREATE TABLE adminer (i)'); // otherwise creates empty file
		$link->query('DROP TABLE adminer');
		return true;
	}

	function drop_databases(array $databases): bool {
		connection()->attach(server_parts(array("path" => ":memory:")), '', ''); // to unlock file, doesn't work in PDO on Windows
		foreach ($databases as $db) {
			if (!check_sqlite_name($db)) {
				return false;
			}
			if (!@unlink(file_from_uri($db))) {
				connection()->error = lang(44);
				return false;
			}
		}
		return true;
	}

	function rename_database(string $name, string $collation): bool {
		if (!check_sqlite_name($name)) {
			return false;
		}
		connection()->attach(server_parts(array("path" => ":memory:")), '', '');
		connection()->error = lang(44);
		return @rename(file_from_uri(DB), file_from_uri($name));
	}

	function auto_increment(): string {
		return " PRIMARY KEY AUTOINCREMENT";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$use_all_fields = ($table == "" || $foreign || $engine || $comment !== null);
		foreach ($fields as $field) {
			if ($field[0] != "" || !$field[1] || $field[2] || $field[1][5]) { // ADD COLUMN can't end with a -- comment
				$use_all_fields = true;
				break;
			}
		}
		$alter = array();
		$originals = array();
		foreach ($fields as $field) {
			if ($field[1]) {
				$alter[] = ($use_all_fields ? $field[1] : "ADD " . implode($field[1]));
				if ($field[0] != "") {
					$originals[$field[0]] = $field[1][0];
				}
			}
		}
		if (!$use_all_fields) {
			foreach ($alter as $val) {
				if (!queries("ALTER TABLE " . table($table) . " $val")) {
					return false;
				}
			}
			if ($table != $name && !queries("ALTER TABLE " . table($table) . " RENAME TO " . table($name))) {
				return false;
			}
		} elseif (!recreate_table($table, $name, $alter, $originals, $foreign, $auto_increment, array(), "", "", $engine, $comment)) {
			return false;
		}
		if ($auto_increment) {
			queries("BEGIN");
			queries("UPDATE sqlite_sequence SET seq = $auto_increment WHERE name = " . q($name)); // ignores error
			if (!connection()->affected_rows) {
				queries("INSERT INTO sqlite_sequence (name, seq) VALUES (" . q($name) . ", $auto_increment)");
			}
			queries("COMMIT");
		}
		return true;
	}

	/** Recreate table
	* @param string $table original name
	* @param string $name new name
	* @param list<list<string>> $fields [process_field()], empty to preserve
	* @param string[] $originals [$original => idf_escape($new_column)], empty to preserve
	* @param string[] $foreign [format_foreign_key()], empty to preserve
	* @param numeric-string|'' $auto_increment set auto_increment to this value, "" to preserve
	* @param list<array{string, string, list<string>|'DROP'}> $indexes [[$type, $name, $columns]], empty to preserve
	* @param string $drop_check name of the CHECK constraint to drop, its clause if unnamed
	* @param string $add_check CHECK constraint to add including CHECK and optionally CONSTRAINT name
	* @param ?string $comment table comment, null to preserve
	*/
	function recreate_table(
		string $table,
		string $name,
		array $fields,
		array $originals,
		array $foreign,
		string $auto_increment = "",
		$indexes = array(),
		string $drop_check = "",
		string $add_check = "",
		string $engine = "",
		?string $comment = null
	): bool {
		if ($table != "") {
			if (!$fields) {
				foreach (fields($table) as $key => $field) {
					if ($indexes) {
						$field["auto_increment"] = 0;
					}
					$fields[] = process_field($field, $field);
					$originals[$key] = idf_escape($key);
				}
			}
			$primary_key = false;
			foreach ($fields as $field) {
				if ($field[6]) {
					$primary_key = true;
				}
			}
			$drop_indexes = array();
			foreach ($indexes as $key => $val) {
				if ($val[2] == "DROP") {
					$drop_indexes[$val[1]] = true;
					unset($indexes[$key]);
				}
			}
			foreach (indexes($table) as $key_name => $index) {
				$columns = array();
				foreach ($index["columns"] as $key => $column) {
					if (!$originals[$column]) {
						continue 2;
					}
					$columns[] = $originals[$column] . ($index["descs"][$key] ? " DESC" : "");
				}
				if (!$drop_indexes[$key_name]) {
					if ($index["type"] != "PRIMARY" || !$primary_key) {
						$indexes[] = array($index["type"], $key_name, $columns);
					}
				}
			}
			foreach ($indexes as $key => $val) {
				if ($val[0] == "PRIMARY") {
					unset($indexes[$key]);
					$foreign[] = "  PRIMARY KEY (" . implode(", ", $val[2]) . ")";
				} elseif (preg_match('~^sqlite_autoindex_~', $val[1])) { // created by a UNIQUE constraint, the name is reserved
					unset($indexes[$key]);
					$foreign[] = "  UNIQUE (" . implode(", ", $val[2]) . ")";
				}
			}
			foreach (foreign_keys($table) as $key_name => $foreign_key) {
				foreach ($foreign_key["source"] as $key => $column) {
					if (!$originals[$column]) {
						continue 2;
					}
					$foreign_key["source"][$key] = idf_unescape($originals[$column]);
				}
				if (!isset($foreign[" $key_name"])) {
					$foreign[] = " " . format_foreign_key($foreign_key);
				}
			}
			queries("PRAGMA foreign_keys = 0"); // DROP TABLE would carry out ON DELETE actions of the referencing tables, the pragma is a no-op inside a transaction
			queries("PRAGMA legacy_alter_table = 1"); // RENAME TO would fail on triggers and views of other tables referencing the dropped table
			queries("BEGIN");
		}
		$changes = array();
		$comments = array(); // the comments are written as -- after the definitions
		foreach ($fields as $field) {
			if (preg_match('~GENERATED~', $field[3])) {
				unset($originals[array_search($field[0], $originals)]);
			}
			if (preg_match("~^ COMMENT ('.*')$~s", $field[5], $match)) { // process_field() uses the MySQL syntax
				$comments[count($changes)] = idf_unescape($match[1]);
			}
			unset($field[5]);
			$changes[] = "  " . implode($field);
		}
		$changes = array_merge($changes, array_values(array_filter($foreign))); // array_values() - the edited foreign keys have string keys, the commas below need positions
		foreach (driver()->checkConstraints($table) as $key => $check) {
			if ($key != $drop_check) {
				$changes[] = " " . ($key != $check ? " CONSTRAINT " . idf_escape($key) : "") . " CHECK ($check)";
			}
		}
		if ($add_check) {
			$changes[] = "  $add_check";
		}
		$temp_name = ($table != "" && $table == $name ? "adminer_$name" : $name);
		if ($table != "" && (!$engine || $comment === null)) {
			$status = table_status1($table);
			$engine = $engine ?: idx($status, "Engine");
			$comment = ($comment === null ? idx($status, "Comment", "") : $comment);
		}
		$line_comment = function ($text) {
			return ($text != "" ? " -- " . preg_replace('~[\r\n]+~', ' ', $text) : "");
		};
		$create = "CREATE TABLE " . table($temp_name) . " (" . $line_comment($comment) . "\n";
		foreach ($changes as $i => $change) {
			$create .= $change . ($i < count($changes) - 1 ? "," : "") . $line_comment(idx($comments, $i)) . "\n";
		}
		if (!queries("$create)" . ($engine != "table" && in_array($engine, driver()->engines()) ? " $engine" : ""))) {
			// implicit ROLLBACK to not overwrite connection()->error
			return false;
		}
		if ($table != "") {
			if (
				$originals && !queries("INSERT INTO " . table($temp_name) . " (" . implode(", ", $originals) . ") SELECT "
					. implode(", ", array_map('Adminer\idf_escape', array_keys($originals))) . " FROM " . table($table))
			) {
				return false;
			}
			$triggers = array();
			foreach (triggers($table) as $trigger_name => $timing_event) {
				$trigger = trigger($trigger_name, $table);
				$triggers[] = "CREATE TRIGGER " . idf_escape($trigger_name) . " " . implode(" ", $timing_event) . " ON " . table($name) . "\n$trigger[Statement]";
			}
			$auto_increment = $auto_increment ? "" : get_val("SELECT seq FROM sqlite_sequence WHERE name = " . q($table)); // if $auto_increment is set then it will be updated later
			if (
				!queries("DROP TABLE " . table($table)) // drop before creating indexes and triggers to allow using old names
				|| ($table == $name && !queries("ALTER TABLE " . table($temp_name) . " RENAME TO " . table($name)))
				|| !alter_indexes($name, $indexes)
			) {
				return false;
			}
			if ($auto_increment) {
				queries("UPDATE sqlite_sequence SET seq = $auto_increment WHERE name = " . q($name)); // ignores error
			}
			foreach ($triggers as $trigger) {
				if (!queries($trigger)) {
					return false;
				}
			}
			if (get_rows("PRAGMA foreign_key_check(" . table($name) . ")")) {
				connection()->error = "FOREIGN KEY constraint failed"; // the message of SQLite which checked the copied rows with foreign_keys enabled
				return false;
			}
			queries("COMMIT");
			// after a failure, the pragmas are left until the connection closes together with the implicit ROLLBACK
			queries("PRAGMA foreign_keys = 1");
			queries("PRAGMA legacy_alter_table = 0");
		}
		return true;
	}

	function index_sql(string $table, string $type, string $name, string $columns): string {
		return "CREATE $type " . ($type != "INDEX" ? "INDEX " : "")
			. idf_escape($name != "" ? $name : uniqid($table . "_"))
			. " ON " . table($table)
			. " $columns"
		;
	}

	function alter_indexes(string $table, $alter) {
		foreach ($alter as $primary) {
			if ($primary[0] == "PRIMARY") {
				return recreate_table($table, $table, array(), array(), array(), "", $alter);
			}
		}
		foreach (array_reverse($alter) as $val) {
			if (
				!queries($val[2] == "DROP"
				? "DROP INDEX " . idf_escape($val[1])
				: index_sql($table, $val[0], $val[1], "(" . implode(", ", $val[2]) . ")"))
			) {
				return false;
			}
		}
		return true;
	}

	function truncate_tables(array $tables): bool {
		return apply_queries("DELETE FROM", $tables);
	}

	function drop_views(array $views) {
		return apply_queries("DROP VIEW", $views);
	}

	function drop_tables(array $tables) {
		return apply_queries("DROP TABLE", $tables);
	}

	function move_tables(array $tables, array $views, string $target): bool {
		return false;
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array("Statement" => "BEGIN\n\t;\nEND");
		}
		$idf = '(?:[^`"\s]+|`[^`]*`|"[^"]*")+';
		$trigger_options = trigger_options();
		preg_match(
			"~^CREATE\\s+TRIGGER\\s*$idf\\s*(" . implode("|", $trigger_options["Timing"]) . ")\\s+([a-z]+)(?:\\s+OF\\s+($idf))?\\s+ON\\s*$idf\\s*(?:FOR\\s+EACH\\s+ROW\\s+)?(.*)~is",
			get_val("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = " . q($name)),
			$match
		);
		if (!$match) {
			return array();
		}
		$of = $match[3];
		return array(
			"Timing" => strtoupper($match[1]),
			"Event" => strtoupper($match[2]) . ($of ? " OF" : ""),
			"Of" => idf_unescape($of),
			"Trigger" => $name,
			"Statement" => $match[4],
		);
	}

	function triggers(string $table): array {
		$return = array();
		$trigger_options = trigger_options();
		foreach (get_rows("SELECT * FROM sqlite_master WHERE type = 'trigger' AND tbl_name = " . q($table)) as $row) {
			preg_match('~^CREATE\s+TRIGGER\s*(?:[^`"\s]+|`[^`]*`|"[^"]*")+\s*(' . implode("|", $trigger_options["Timing"]) . ')\s*(.*?)\s+ON\b~i', $row["sql"], $match);
			$return[$row["name"]] = array($match[1], $match[2]);
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER", "INSTEAD OF"),
			"Event" => array("INSERT", "UPDATE", "UPDATE OF", "DELETE"),
			"Type" => array("FOR EACH ROW"),
		);
	}

	function last_id($result): string {
		return get_val("SELECT LAST_INSERT_ROWID()");
	}

	function explain(Db $connection, string $query) {
		return $connection->query("EXPLAIN QUERY PLAN $query");
	}

	function found_rows(array $table_status, array $where) {
	}

	function types(bool $extensions = false): array {
		return array();
	}

	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$return = get_val("SELECT sql FROM sqlite_master WHERE type IN ('table', 'view') AND name = " . q($table));
		foreach (indexes($table) as $name => $index) {
			if ($name == '' || $index['type'] == 'FULLTEXT') { // FULLTEXT is the pseudo-index of an FTS table, it is a part of CREATE VIRTUAL TABLE
				continue;
			}
			$return .= ";\n\n" . index_sql($table, $index['type'], $name, "(" . implode(", ", array_map('Adminer\idf_escape', $index['columns'])) . ")");
		}
		return $return;
	}

	function truncate_sql(string $table): string {
		return "DELETE FROM " . table($table);
	}

	function use_sql(string $database, string $style = ""): string {
		return "";
	}

	function trigger_sql(string $table): string {
		return implode(get_vals("SELECT sql || ';;\n' FROM sqlite_master WHERE type = 'trigger' AND tbl_name = " . q($table)));
	}

	function show_variables(): array {
		$return = array();
		foreach (get_rows("PRAGMA pragma_list") as $row) {
			$name = $row["name"];
			if ($name != "pragma_list" && $name != "compile_options") {
				$return[$name] = array($name, '');
				foreach (get_rows("PRAGMA $name") as $row) {
					$return[$name][1] .= implode(", ", $row) . "\n";
				}
			}
		}
		return $return;
	}

	function show_status(): array {
		$return = array();
		foreach (get_vals("PRAGMA compile_options") as $option) {
			$return[] = explode("=", $option, 2) + array('', '');
		}
		return $return;
	}

	function convert_field(array $field) {
	}

	function unconvert_field(array $field, string $return): string {
		return $return;
	}

	function support(string $feature): bool {
		return preg_match('~^(check|columns|comment|database|drop_col|dump|fast_status|indexes|descidx|move_col|sql|status|table|transaction_ddl|trigger|variables|view|view_trigger)$~', $feature);
	}
}

?>
<?php
/**
* @author Jakub Cernohuby
* @author Vladimir Stastka
* @author Jakub Vrana
*/

add_driver("mssql", "MS SQL");

if (isset($_GET["mssql"])) {
	define('Adminer\DRIVER', "mssql");

	if (extension_loaded("sqlsrv") && $_GET["ext"] != "pdo") {
		class Db extends SqlDb {
			public $extension = "SQLSRV";
			public $timeout = 0; // seconds, limits the next query only
			private $link, $result, $warnings, $transaction = false;
			private $query_timeout = 0; // seconds set by timeout(), limits all queries

			private function get_error(): void {
				$this->error = "";
				foreach (sqlsrv_errors() as $error) {
					$this->errno = $error["code"];
					$this->error .= "$error[message]\n";
				}
				$this->error = rtrim($this->error);
			}

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				sqlsrv_configure("WarningsReturnAsErrors", 0); // a message from the server would stop sqlsrv_next_result(), e.g. between the result sets of sp_helpdb
				$connection_info = array("UID" => $username, "PWD" => $password, "CharacterSet" => "UTF-8", "ReturnDatesAsStrings" => true); // DateTime would lose fractional seconds and the offset
				if (isset($_GET["sql"]) && !self::$instance) {
					$connection_info["MultipleActiveResultSets"] = false; // MARS rolls back BEGIN TRANSACTION after each command, other pages and explain() need it
				}
				$ssl = adminer()->connectSsl();
				if (isset($ssl["Encrypt"])) {
					$connection_info["Encrypt"] = $ssl["Encrypt"];
				}
				if (isset($ssl["TrustServerCertificate"])) {
					$connection_info["TrustServerCertificate"] = $ssl["TrustServerCertificate"];
				}
				$db = adminer()->database();
				if ($db != "") {
					$connection_info["Database"] = $db;
				}
				$port = $server["port"];
				$this->link = @sqlsrv_connect($server["host"] . ($port ? ",$port" : ""), $connection_info);
				if ($this->link) {
					$info = sqlsrv_server_info($this->link);
					$this->server_info = $info['SQLServerVersion'];
				} else {
					$this->get_error();
				}
				return ($this->link ? '' : $this->error);
			}

			function quote(string $string): string {
				return unicode_prefix($string) . "'" . str_replace("'", "''", $string) . "'";
			}

			function select_db(string $database) {
				return $this->query(use_sql($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$result = $this->execute($query); //! "Scrollable" => "keyset" unless $unbuffered
				$this->error = "";
				if (!$result) {
					$this->get_error();
					return false;
				}
				return $this->store_result($result);
			}

			function multi_query(string $query) {
				$this->result = $this->execute($query);
				$this->error = "";
				if (!$this->result) {
					$this->get_error();
					return false;
				}
				return true;
			}

			/** Send a query
			* @return resource|false
			*/
			private function execute(string $query) {
				return adminer()->executeQuery($query, function () use ($query) {
					return sqlsrv_query($this->link, $query, array(), $this->options());
				});
			}

			/** Get the options of sqlsrv_query() limiting the execution time
			* @return array{QueryTimeout: int}
			*/
			private function options(): array {
				$return = array("QueryTimeout" => ($this->timeout ?: $this->query_timeout)); // 0 - no limit
				$this->timeout = 0;
				return $return;
			}

			function timeout(int $ms): bool {
				$this->query_timeout = (int) ceil($ms / 1000); // QueryTimeout rejects a float
				return true;
			}

			function store_result($result = null) {
				if (!$result) {
					$result = $this->result;
				}
				if (!$result) {
					return false;
				}
				$this->warnings = sqlsrv_errors(SQLSRV_ERR_WARNINGS); // sqlsrv_field_metadata() discards them
				if (sqlsrv_field_metadata($result)) {
					return new Result($result);
				}
				$this->affected_rows = sqlsrv_rows_affected($result);
				return true;
			}

			function next_result(): bool {
				if (!$this->result) {
					return false;
				}
				$return = sqlsrv_next_result($this->result);
				if ($return === false) { // null is the end of the result sets, false is an error
					$this->get_error();
					$this->result = null; // report the error in the next iteration and stop there
					return true;
				}
				return !!$return;
			}

			/** Get the messages printed by the current result set
			* @return list<string>
			*/
			function warnings(): array {
				$return = array();
				foreach ((array) $this->warnings as $warning) {
					$return[] = $warning["message"];
				}
				return $return;
			}

			function inTransaction(): bool {
				return $this->transaction || (isset($_GET["sql"]) && get_val("SELECT @@TRANCOUNT", 0, $this)); // the extension doesn't know about BEGIN TRANSACTION typed in SQL command
			}

			/** Send a transaction command by the API
			* @param callable(resource): bool $function
			*/
			private function transaction_command(string $query, callable $function): bool {
				return adminer()->executeQuery($query, function () use ($function) {
					return $function($this->link);
				});
			}

			function begin(): bool {
				// BEGIN TRANSACTION sent as a separate query is rolled back at the end of its batch under MARS enabled by default
				$this->transaction = $this->transaction_command("BEGIN", 'sqlsrv_begin_transaction');
				if (!$this->transaction) {
					$this->get_error();
				}
				return $this->transaction;
			}

			function commit(): bool {
				if ($this->transaction && !$this->transaction_command("COMMIT", 'sqlsrv_commit')) { // the API refuses to commit a transaction not started by it
					$this->get_error();
					return false;
				}
				$this->transaction = false;
				return true;
			}

			function rollback(): bool {
				if (!$this->transaction && isset($_GET["sql"])) {
					return !!$this->query("IF @@TRANCOUNT > 0 ROLLBACK"); // BEGIN TRANSACTION typed in SQL command
				}
				if ($this->transaction && !$this->transaction_command("ROLLBACK", 'sqlsrv_rollback')) {
					$this->get_error();
					return false;
				}
				$this->transaction = false;
				return true;
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 0, $fields;

			function __construct($result) {
				$this->result = $result;
				// $this->num_rows = sqlsrv_num_rows($result); // available only in scrollable results
			}

			function fetch_assoc() {
				return sqlsrv_fetch_array($this->result, SQLSRV_FETCH_ASSOC);
			}

			function fetch_row() {
				return sqlsrv_fetch_array($this->result, SQLSRV_FETCH_NUMERIC);
			}

			function fetch_field(): \stdClass {
				if (!$this->fields) {
					$this->fields = sqlsrv_field_metadata($this->result);
				}
				// ODBC type codes, https://learn.microsoft.com/sql/odbc/reference/appendixes/sql-data-types
				$types = array(
					-155 => "datetimeoffset", "time",
					-152 => "xml", "varbinary", "sql_variant", // -151 - geometry, geography and hierarchyid are returned as binary
					-11 => "uniqueidentifier", "ntext", "nvarchar", "nchar", "bit", "tinyint", "bigint", "image", "varbinary", "binary", "text",
					1 => "char", "numeric", "decimal", "int", "smallint", "float", "real", "float",
					12 => "varchar",
					91 => "date", "time", "datetime",
				);
				$field = $this->fields[$this->offset++];
				$return = new \stdClass;
				$return->name = $field["Name"];
				$return->native_type = idx($types, $field["Type"], "");
				return $return;
			}
		}

		function last_id($result): string {
			return (string) get_val("SELECT SCOPE_IDENTITY()"); // @@IDENTITY can return trigger INSERT; SCOPE_IDENTITY() is NULL if the table has no IDENTITY column
		}

		function explain(Db $connection, string $query) {
			$connection->query("SET SHOWPLAN_ALL ON");
			$return = $connection->query($query);
			$connection->query("SET SHOWPLAN_ALL OFF"); // connection is used also for indexes
			return $return;
		}

	} else {
		abstract class MssqlDb extends PdoDb {
			function quote(string $string): string {
				return unicode_prefix($string) . parent::quote($string);
			}

			function select_db(string $database) {
				// database selection is separated from the connection so dbname in DSN can't be used
				return $this->query(use_sql($database));
			}

			function lastInsertId() {
				return $this->pdo->lastInsertId();
			}

			function inTransaction(): bool {
				// PDO knows only the transactions started by it, not BEGIN TRANSACTION typed in SQL command
				return parent::inTransaction() || (isset($_GET["sql"]) && get_val("SELECT @@TRANCOUNT"));
			}

			function rollback(): bool {
				return (parent::inTransaction() || !isset($_GET["sql"]) ? parent::rollback() : !!$this->query("IF @@TRANCOUNT > 0 ROLLBACK"));
			}

			/** Get the messages printed by the current result set
			* @return list<string>
			*/
			function warnings(): array {
				/** @var PdoResult|bool */
				$result = $this->multi;
				if (!is_object($result)) {
					return array();
				}
				$error = $result->errorInfo(); // the messages are reported as a warning of the statement
				return array((string) $error[2]);
			}
		}

		function last_id($result): string {
			return connection()->lastInsertId();
		}

		function explain(Db $connection, string $query) {
		}

		if (extension_loaded("pdo_sqlsrv")) {
			class Db extends MssqlDb {
				public $extension = "PDO_SQLSRV";
				public $timeout = 0; // seconds, limits the next query only
				private $query_timeout = 0; // seconds set by timeout(), limits all queries

				function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
					$port = $server["port"];
					$dsn = "sqlsrv:Server=$server[host]" . ($port ? ",$port" : "")
						. (isset($_GET["sql"]) && !self::$instance ? ";MultipleActiveResultSets=0" : ""); // the same as in SQLSRV
					$ssl = adminer()->connectSsl();
					foreach (array("Encrypt", "TrustServerCertificate") as $key) {
						if (isset($ssl[$key])) {
							$dsn .= ";$key=" . ($ssl[$key] ? 1 : 0); // the DSN accepts only 1 and 0
						}
					}
					// without SQLSRV_ATTR_DIRECT_QUERY, the queries run through sp_prepexec, which reverts SET IDENTITY_INSERT after each of them
					return $this->dsn($dsn, $username, $password, array(\PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
				}

				function query(string $query, bool $unbuffered = false) {
					if (!$this->timeout) {
						return parent::query($query, $unbuffered);
					}
					$this->pdo->setAttribute(\PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->timeout);
					$this->timeout = 0;
					$return = parent::query($query, $unbuffered);
					$this->pdo->setAttribute(\PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->query_timeout);
					return $return;
				}

				function timeout(int $ms): bool {
					$this->query_timeout = (int) ceil($ms / 1000); // the attribute rejects a float
					return $this->pdo->setAttribute(\PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->query_timeout);
				}
			}

		} elseif (extension_loaded("pdo_dblib")) {
			class Db extends MssqlDb {
				public $extension = "PDO_DBLIB";

				function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
					$port = $server["port"];
					$socket = $server["socket"];
					$options = array(
						1001 => 0, // PDO::DBLIB_ATTR_QUERY_TIMEOUT, any driver option limits queries to PDO::ATTR_TIMEOUT defaulting to 30 seconds and a timeout closes the connection
						1002 => true, // PDO::DBLIB_ATTR_STRINGIFY_UNIQUEIDENTIFIER available since PHP 7.0, without it uniqueidentifier is returned as 16 raw bytes
					);
					$return = $this->dsn("dblib:charset=utf8;host=$server[host]" . ($port != "" ? ";port=$port" : ($socket != "" ? ";unix_socket=$socket" : "")), $username, $password, $options);
					if (!$return) {
						// DB-Library turns these options off, a generated column or an indexed view can't be created without them
						$this->query("SET ANSI_NULLS, QUOTED_IDENTIFIER, CONCAT_NULL_YIELDS_NULL, ANSI_WARNINGS, ANSI_PADDING ON");
						// the extension doesn't support PDO::ATTR_SERVER_VERSION; SERVERPROPERTY() returns sql_variant, which it reads as an empty string
						$this->server_info = get_val("SELECT CAST(SERVERPROPERTY('ProductVersion') AS varchar(20))", 0, $this);
					}
					return $return;
				}
			}
		}
	}


	class Driver extends SqlDriver {
		static $extensions = array("SQLSRV", "PDO_SQLSRV", "PDO_DBLIB");
		static $jush = "mssql";

		static $serverSocket = true; // PDO_DBLIB

		public $insertFunctions = array("date|time" => "getdate");
		public $editFunctions = array(
			"int|decimal|real|float|money|datetime" => "+/-",
			"char|text" => "+",
		);

		public $functions = array("len", "lower", "round", "upper");
		public $grouping = array("avg", "count", "count distinct", "max", "min", "sum");
		public $generated = array("PERSISTED", "VIRTUAL");
		public $onActions = "NO ACTION|CASCADE|SET NULL|SET DEFAULT";
		public $inout = "|OUTPUT"; // T-SQL has no keyword for an input parameter

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "LIKE", "LIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT IN", "IS NOT NULL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			if ($server == "") {
				$server = "localhost:1433";
			}
			return parent::connect($server, $username, $password);
		}

		function select(string $table, array $select, array $where, array $group, array $order = array(), int $limit = 1, ?int $page = 0, bool $print = false) {
			if ($page && !$order) {
				$order = array("(SELECT NULL)"); // OFFSET added by limit() requires ORDER BY
			}
			return parent::select($table, $select, $where, $group, $order, $limit, $page, $print);
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array(
				lang(36) => array(
					"tinyint" => 3, "smallint" => 5, "int" => 10, "bigint" => 20, "bit" => 1, "decimal" => 0, "numeric" => 0,
					"real" => 12, "float" => 53, "smallmoney" => 10, "money" => 20, "vector" => 0,
				),
				lang(37) => array("date" => 10, "smalldatetime" => 19, "datetime" => 23, "datetime2" => 19, "time" => 8, "datetimeoffset" => 26),
				lang(38) => array(
					"char" => 8000, "varchar" => 8000, "text" => 2147483647, "nchar" => 4000, "nvarchar" => 4000, "ntext" => 1073741823,
					"uniqueidentifier" => 36, "xml" => 2147483647, "json" => 2147483647, "sql_variant" => 8000, "hierarchyid" => 892,
				),
				lang(39) => array("binary" => 8000, "varbinary" => 8000, "image" => 2147483647),
				lang(41) => array("geometry" => 0, "geography" => 0),
			);
		}

		function types(): array {
			$unknown = $this->unknownTypes(); // before parent::types() which reads the filtered types
			return parent::types() + array_fill_keys($unknown, 0);
		}

		function structuredTypes(): array {
			$unknown = $this->unknownTypes();
			return array_merge(parent::structuredTypes(), $unknown);
		}

		/** Get the types of the server which Adminer doesn't know; drop the known types which the server doesn't have
		* @return list<string>
		*/
		private function unknownTypes(): array {
			static $return;
			if ($return === null) {
				$return = array();
				$types = array_flip(get_vals("SELECT name FROM sys.types WHERE is_user_defined = 0 ORDER BY name"));
				if ($types) {
					foreach ($this->types as $group => $group_types) {
						foreach ($group_types as $type => $length) {
							if (isset($types[$type])) {
								unset($types[$type]);
							} else {
								unset($this->types[$group][$type]);
							}
						}
						if (!$this->types[$group]) {
							unset($this->types[$group]);
						}
					}
					$return = array_keys($types);
				}
			}
			return $return;
		}

		function typeName(\stdClass $field): string {
			// PDO_SQLSRV reports the MS SQL type in sqlsrv:decl_type, its native_type is always "string"
			return idx((array) $field, 'sqlsrv:decl_type', parent::typeName($field));
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$fields = fields($table);
			$update = array();
			$where = array();
			$set = reset($rows);
			$columns = "c" . implode(", c", range(1, count($set)));
			$c = 0;
			$insert = array();
			foreach ($set as $key => $val) {
				$c++;
				$name = idf_unescape($key);
				if (!$fields[$name]["auto_increment"]) {
					$insert[$key] = "c$c";
				}
				if (isset($primary[$name])) {
					$where[] = "$key = c$c";
				} else {
					$update[] = "$key = c$c";
				}
			}
			$values = array();
			foreach ($rows as $set) {
				$values[] = "(" . implode(", ", $set) . ")";
			}
			if ($where) {
				$identity = queries("SET IDENTITY_INSERT " . table($table) . " ON");
				$return = queries(
					"MERGE " . table($table) . " USING (VALUES\n\t" . implode(",\n\t", $values) . "\n) AS source ($columns) ON " . implode(" AND ", $where) //! source, c1 - possible conflict
					. ($update ? "\nWHEN MATCHED THEN UPDATE SET " . implode(", ", $update) : "")
					// ; is mandatory
					. "\nWHEN NOT MATCHED THEN INSERT (" . implode(", ", array_keys($identity ? $set : $insert)) . ") VALUES (" . ($identity ? $columns : implode(", ", $insert)) . ");"
				);
				if ($identity) {
					queries("SET IDENTITY_INSERT " . table($table) . " OFF");
				}
			} else {
				$return = queries("INSERT INTO " . table($table) . " (" . implode(", ", array_keys($set)) . ") VALUES\n" . implode(",\n", $values));
			}
			return $return;
		}

		function begin() {
			remember_query("BEGIN TRANSACTION");
			return $this->conn->begin();
		}

		function slowQuery(string $query, int $timeout) {
			// the server has no execution time limit, LOCK_TIMEOUT limits only waiting for locks
			if ($this->conn->extension != "PDO_DBLIB") { // DB-Library closes the connection after a timeout, the following queries would fail
				$this->conn->timeout = $timeout;
				return $query;
			}
		}

		function convertSearch(string $idf, array $val, array $field): string {
			// these types support no comparison operator, not even LIKE, or accept no text value; the other types are converted implicitly
			// rowversion is compared with the value displayed in select
			return convert_field($field) ?: (preg_match('~^(bit|n?text|xml|json|vector|uniqueidentifier|sql_variant|hierarchyid|geography|geometry)$~', $field["type"])
				? "CAST($idf AS nvarchar(max))"
				: $idf
			);
		}

		function quoteBinary(string $s): string {
			return "0x" . bin2hex($s);
		}

		function warnings() {
			$return = array();
			foreach ($this->conn->warnings() as $message) {
				$message = trim(preg_replace('~^(\[[^]]+])+~', '', $message)); // the messages are prefixed by [Microsoft][ODBC Driver][SQL Server], sp_helpdb prints an empty one
				if ($message != "") {
					$return[] = $message;
				}
			}
			return nl_br(h(implode("\n", $return)));
		}

		function tableHelp(string $name, bool $is_view = false) {
			$links = array(
				"sys" => "catalog-views/sys-",
				"INFORMATION_SCHEMA" => "information-schema-views/",
			);
			$link = $links[get_schema()];
			if ($link) {
				return "relational-databases/system-$link" . preg_replace('~_~', '-', strtolower($name)) . "-transact-sql";
			}
		}

		function quoteStart(): string {
			return '\[|' . parent::quoteStart();
		}

		function quoteEnd(string $start): string {
			return ($start == '[' ? '(]])|](?!\z)' : parent::quoteEnd($start)); // \z - the second ] can be in the next chunk of the file
		}

		function isSystem(string $db, string $schema = ""): bool {
			return ($schema != ""
				// the fixed schemas present in every database, dbo is the default user schema
				? information_schema($db, $schema) || preg_match('~^(guest|db_(owner|accessadmin|securityadmin|ddladmin|backupoperator|(deny)?data(reader|writer)))$~', $schema)
				: in_array($db, array("master", "tempdb", "model", "msdb"))
			);
		}
	}



	/** Get the N prefix of a string literal holding a non-ASCII character */
	function unicode_prefix(string $string): string {
		return (strlen($string) != utf8_length($string) ? "N" : ""); // the prefix is not used always because comparing a varchar column with an nvarchar value prevents using an index
	}

	function idf_escape(string $idf): string {
		return "[" . str_replace("]", "]]", $idf) . "]";
	}

	function table(string $idf): string {
		return ($_GET["ns"] != "" ? idf_escape($_GET["ns"]) . "." : "") . idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		return get_vals("SELECT name FROM sys.databases WHERE name NOT IN ('master', 'tempdb', 'model', 'msdb')");
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return ($offset
			? " $query$where$separator" . "OFFSET $offset ROWS FETCH NEXT $limit ROWS ONLY"
			: ($limit ? " TOP ($limit)" : "") . " $query$where" // OFFSET doesn't work in DELETE and UPDATE
		);
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return limit($query, $where, 1, 0, $separator);
	}

	function db_collation(string $db, array $collations): ?string {
		static $return; // the database list asks for each database
		if ($return === null) {
			$return = get_key_vals("SELECT name, collation_name FROM sys.databases");
		}
		return $return[$db];
	}

	function logged_user(): string {
		return get_val("SELECT SUSER_NAME()");
	}

	function tables_list(): array {
		return get_key_vals("SELECT name, type_desc FROM sys.all_objects WHERE schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND type IN ('S', 'U', 'V') ORDER BY name");
	}

	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			connection()->select_db($db);
			$return[$db] = get_val("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES");
		}
		return $return;
	}

	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$sizes = array();
		// a page is 8 KB; sys.dm_db_partition_stats requires the VIEW DATABASE STATE permission so sizes are optional
		foreach (
			($fast ? array() : get_rows("SELECT object_id, SUM(CASE WHEN index_id < 2 THEN row_count ELSE 0 END) AS [Rows],
SUM(CASE WHEN index_id < 2 THEN used_page_count ELSE 0 END) * 8192 AS Data_length,
SUM(CASE WHEN index_id > 1 THEN used_page_count ELSE 0 END) * 8192 AS Index_length,
SUM(reserved_page_count - used_page_count) * 8192 AS Data_free
FROM sys.dm_db_partition_stats" . ($name != "" ? "
WHERE object_id = OBJECT_ID(" . q(table($name)) . ")" : "") . "
GROUP BY object_id", null, "")) as $row
		) {
			$object_id = $row["object_id"];
			unset($row["object_id"]);
			$sizes[$object_id] = $row;
		}
		foreach (
			get_rows("SELECT ao.object_id, ao.name AS Name, ao.type_desc AS Engine,
	(SELECT cast(value as varchar(max)) FROM fn_listextendedproperty('MS_Description', 'SCHEMA', schema_name(schema_id), 'TABLE', ao.name, null, null)) AS Comment,
	CASE WHEN EXISTS (SELECT 1 FROM sys.indexes i WHERE i.object_id = ao.object_id AND i.is_disabled = 1) THEN 1 END AS invalid_index
FROM sys.all_objects AS ao
WHERE schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND type IN ('S', 'U', 'V') " . ($name != "" ? "AND name = " . q($name) : "ORDER BY name")) as $row
		) {
			$object_id = $row["object_id"];
			unset($row["object_id"]);
			$return[$row["Name"]] = $row + idx($sizes, $object_id, array());
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return $table_status["Engine"] == "VIEW";
	}

	function fk_support(array $table_status): bool {
		return true;
	}

	/** Get the length of a column or of a routine parameter */
	function type_length(string $type, array $row): string {
		return (preg_match("~char|binary~", $type)
			? ($row["max_length"] == -1 ? "max" : intval($row["max_length"]) / ($type[0] == 'n' ? 2 : 1)) // -1 - varchar(max), the other types report it too
			: ($type == "decimal"
				? "$row[precision],$row[scale]"
				: (preg_match('~^(datetime2|datetimeoffset|time)$~', $type)
					? $row["scale"] // the number of fractional seconds digits, 7 by default
					: ($type == "vector" ? (intval($row["max_length"]) - 8) / 4 : "") // a dimension takes 4 bytes, the header 8
				)
			)
		);
	}

	function fields(string $table): array {
		$comments = get_key_vals("SELECT objname, cast(value as varchar(max)) FROM fn_listextendedproperty('MS_DESCRIPTION', 'schema', " . q(get_schema())
			. ", 'table', " . q($table) . ", 'column', NULL)");
		$return = array();
		$table_id = get_val("SELECT object_id FROM sys.all_objects WHERE schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND type IN ('S', 'U', 'V') AND name = " . q($table));
		// only a user-defined type is replaced by its base type, a system type is stored under the id of another one, e.g. vector under varbinary
		foreach (
			get_rows("SELECT c.max_length, c.precision, c.scale, c.name, c.is_nullable, c.is_identity, c.collation_name,
	COALESCE(bt.name, t.name) type, d.definition [default], d.name default_constraint, i.is_primary_key
FROM sys.all_columns c
JOIN sys.types t ON c.user_type_id = t.user_type_id
LEFT JOIN sys.types bt ON t.system_type_id = bt.user_type_id AND t.is_user_defined = 1
LEFT JOIN sys.default_constraints d ON c.default_object_id = d.object_id
LEFT JOIN sys.index_columns ic ON c.object_id = ic.object_id AND c.column_id = ic.column_id
LEFT JOIN sys.indexes i ON ic.object_id = i.object_id AND ic.index_id = i.index_id
WHERE c.object_id = " . q($table_id)) as $row
		) {
			$type = $row["type"];
			$length = type_length($type, $row);
			// the definition is wrapped in (), a number in (())
			$default = $row["default"];
			$default_sql = false;
			if (preg_match("~^\\(N?('(?:[^']|'')*')\\)$~s", $default, $match)) {
				$default = idf_unescape($match[1]);
			} elseif (preg_match('~^\(\(([-+]?[\d.]+)\)\)$~', $default, $match)) {
				$default = $match[1];
			} elseif ($default !== null) {
				$default = preg_replace('~^\((.*)\)$~s', '\1', $default);
				$default_sql = true;
			}
			$return[$row["name"]] = array(
				"field" => $row["name"],
				"full_type" => $type . ($length != "" ? "($length)" : ""),
				"type" => $type,
				"length" => $length,
				"default" => $default,
				"default_sql" => $default_sql,
				"default_constraint" => $row["default_constraint"],
				"null" => $row["is_nullable"],
				"auto_increment" => $row["is_identity"],
				"collation" => $row["collation_name"],
				"privileges" => ($type == "timestamp" // rowversion can't be inserted or updated
					? array("select" => 1, "where" => 1, "order" => 1)
					: array("insert" => 1, "select" => 1, "update" => 1, "where" => 1, "order" => 1)
				),
				"primary" => $row["is_primary_key"],
				"comment" => $comments[$row["name"]],
			);
		}
		foreach (get_rows("SELECT * FROM sys.computed_columns WHERE object_id = " . q($table_id)) as $row) {
			$return[$row["name"]]["generated"] = ($row["is_persisted"] ? "PERSISTED" : "VIRTUAL");
			$return[$row["name"]]["default"] = $row["definition"];
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$return = array();
		// sp_statistics doesn't return information about primary key
		foreach (
			get_rows("SELECT i.name, key_ordinal, is_unique, is_primary_key, is_disabled, c.name AS column_name, is_descending_key
FROM sys.indexes i
INNER JOIN sys.index_columns ic ON i.object_id = ic.object_id AND i.index_id = ic.index_id
INNER JOIN sys.columns c ON ic.object_id = c.object_id AND ic.column_id = c.column_id
WHERE OBJECT_NAME(i.object_id) = " . q($table), $connection2) as $row
		) {
			$name = $row["name"];
			$return[$name]["type"] = ($row["is_primary_key"] ? "PRIMARY" : ($row["is_unique"] ? "UNIQUE" : "INDEX"));
			$return[$name]["lengths"] = array();
			$return[$name]["invalid"] = !!$row["is_disabled"]; // ALTER INDEX ... DISABLE, a unique one doesn't enforce uniqueness
			$return[$name]["columns"][$row["key_ordinal"]] = $row["column_name"];
			$return[$name]["descs"][$row["key_ordinal"]] = ($row["is_descending_key"] ? '1' : null);
		}
		return $return;
	}

	function view(string $name): array {
		return array("select" => preg_replace(
			'~^(?:[^[]|\[[^]]*])*\s+AS\s+~isU',
			'',
			get_val("SELECT VIEW_DEFINITION FROM INFORMATION_SCHEMA.VIEWS WHERE TABLE_SCHEMA = SCHEMA_NAME() AND TABLE_NAME = " . q($name))
		));
	}

	function collations(): array {
		$return = array();
		foreach (get_vals("SELECT name FROM fn_helpcollations()") as $collation) {
			$return[preg_replace('~_.*~', '', $collation)][] = $collation;
		}
		return $return;
	}

	function information_schema(string $db, string $schema = ""): bool {
		return in_array($schema != "" ? $schema : get_schema(), array("INFORMATION_SCHEMA", "sys"));
	}

	function error(): string {
		return nl_br(h(preg_replace('~^(\[[^]]*])+~m', '', connection()->error)));
	}

	function create_database(string $db, string $collation) {
		return queries("CREATE DATABASE " . idf_escape($db) . (preg_match('~^[a-z0-9_]+$~i', $collation) ? " COLLATE $collation" : ""));
	}

	function drop_databases(array $databases): bool {
		return !!queries("DROP DATABASE " . implode(", ", array_map('Adminer\idf_escape', $databases)));
	}

	function rename_database(string $name, string $collation): bool {
		if (preg_match('~^[a-z0-9_]+$~i', $collation)) {
			queries("ALTER DATABASE " . idf_escape(DB) . " COLLATE $collation");
		}
		queries("ALTER DATABASE " . idf_escape(DB) . " MODIFY NAME = " . idf_escape($name));
		return true; //! false negative "The database name 'test2' has been set."
	}

	function auto_increment(): string {
		return " IDENTITY" . ($_POST["Auto_increment"] != "" ? "(" . number($_POST["Auto_increment"]) . ",1)" : "") . " PRIMARY KEY";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = array();
		$comments = array();
		$orig_fields = fields($table);
		foreach ($fields as $field) {
			$column = idf_escape($field[0]);
			$val = $field[1];
			if (!$val) {
				$alter["DROP"][] = " COLUMN $column";
			} else {
				$orig_comment = idx($orig_fields[$field[0]], "comment");
				if ($val[5] != ($orig_comment != "" ? " COMMENT " . q($orig_comment) : "")) {
					$comments[idf_unescape($val[0])] = array($orig_comment != "", substr($val[5], 9)); // 9 - strlen(" COMMENT ")
				}
				unset($val[5]);
				if (preg_match('~ AS ~', $val[3])) {
					unset($val[1], $val[2]);
				}
				if ($field[0] == "") {
					$alter["ADD"][] = "\n  " . implode("", $val) . ($table == "" ? str_replace(" FOREIGN KEY ($val[0])", "", $foreign[$val[0]]) : ""); // the column constraint can't list the columns
				} else {
					$default = $val[3];
					unset($val[3]); // default values are set separately
					unset($val[6]); //! identity can't be removed
					if ($column != $val[0]) {
						queries("EXEC sp_rename " . q(table($table) . ".$column") . ", " . q(idf_unescape($val[0])) . ", 'COLUMN'");
					}
					$alter["ALTER COLUMN " . implode("", $val)][] = "";
					$orig_field = $orig_fields[$field[0]];
					if (default_value($orig_field) != $default) {
						if ($orig_field["default"] !== null) {
							$alter["DROP"][] = " " . idf_escape($orig_field["default_constraint"]);
						}
						if ($default) {
							$alter["ADD"][] = "\n $default FOR $column";
						}
					}
				}
			}
		}
		if ($table == "") {
			$add = (array) $alter["ADD"];
			foreach ($foreign as $key => $val) {
				if (!is_string($key)) { // string keys hold the foreign keys of a column, appended to it above
					$add[] = "\n$val";
				}
			}
			if (!queries("CREATE TABLE " . table($name) . " (" . implode(",", $add) . "\n)")) {
				return false;
			}
		} else {
			if ($table != $name) {
				queries("EXEC sp_rename " . q(table($table)) . ", " . q($name));
			}
			if ($foreign) {
				$alter[""] = $foreign;
			}
			foreach ($alter as $key => $val) {
				if (!queries("ALTER TABLE " . table($name) . " $key" . implode(",", $val))) {
					return false;
				}
			}
		}
		$property = "@name = N'MS_Description', @level0type = N'Schema', @level0name = " . q(get_schema()) . ", @level1type = N'Table', @level1name = " . q($name);
		foreach ($comments as $key => $val) {
			list($drop, $comment2) = $val;
			$property2 = "$property, @level2type = N'Column', @level2name = " . q($key);
			if ($drop) {
				queries("EXEC sp_dropextendedproperty $property2");
			}
			if ($comment2 != "") {
				queries("EXEC sp_addextendedproperty $property2, @value = $comment2");
			}
		}
		if ($comment !== null) {
			if (idx(table_status1($name), "Comment") != "") {
				queries("EXEC sp_dropextendedproperty $property");
			}
			if ($comment != "") {
				queries("EXEC sp_addextendedproperty $property, @value = " . q($comment));
			}
		}
		return true;
	}

	function alter_indexes(string $table, $alter) {
		$index = array();
		$drop = array();
		$queries = array();
		foreach ($alter as $val) {
			if ($val[2] == "DROP") {
				if (
					$val[0] == "PRIMARY"
					|| ($val[0] == "UNIQUE" && get_val("SELECT is_unique_constraint FROM sys.indexes WHERE object_id = OBJECT_ID(" . q(table($table)) . ") AND name = " . q($val[1])))
				) {
					$drop[] = idf_escape($val[1]);
				} else {
					$index[] = idf_escape($val[1]) . " ON " . table($table);
				}
			} else {
				$queries[] = ($val[0] != "PRIMARY"
					? "CREATE $val[0] " . ($val[0] != "INDEX" ? "INDEX " : "") . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_")) . " ON " . table($table)
					: "ALTER TABLE " . table($table) . " ADD PRIMARY KEY"
				) . " (" . implode(", ", $val[2]) . ")";
			}
		}
		// drop first, a changed index keeps its name
		if ($drop) {
			array_unshift($queries, "ALTER TABLE " . table($table) . " DROP " . implode(", ", $drop));
		}
		if ($index) {
			array_unshift($queries, "DROP INDEX " . implode(", ", $index));
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function found_rows(array $table_status, array $where) {
	}

	function foreign_keys(string $table): array {
		$return = array();
		$on_actions = array("CASCADE", "NO ACTION", "SET NULL", "SET DEFAULT");
		$schema = get_schema();
		foreach (get_rows("EXEC sp_fkeys @fktable_name = " . q($table) . ", @fktable_owner = " . q($schema)) as $row) {
			$foreign_key = &$return[$row["FK_NAME"]];
			// sp_fkeys always returns the database and the schema, the other drivers leave them empty for the current ones
			$foreign_key["db"] = ($row["PKTABLE_QUALIFIER"] == DB ? "" : $row["PKTABLE_QUALIFIER"]);
			$foreign_key["ns"] = ($row["PKTABLE_OWNER"] == $schema ? "" : $row["PKTABLE_OWNER"]);
			$foreign_key["table"] = $row["PKTABLE_NAME"];
			$foreign_key["on_update"] = $on_actions[$row["UPDATE_RULE"]];
			$foreign_key["on_delete"] = $on_actions[$row["DELETE_RULE"]];
			$foreign_key["source"][] = $row["FKCOLUMN_NAME"];
			$foreign_key["target"][] = $row["PKCOLUMN_NAME"];
		}
		return $return;
	}

	function truncate_tables(array $tables): bool {
		return apply_queries("TRUNCATE TABLE", $tables);
	}

	function drop_views(array $views) {
		return queries("DROP VIEW " . implode(", ", array_map('Adminer\table', $views)));
	}

	function drop_tables(array $tables) {
		return queries("DROP TABLE " . implode(", ", array_map('Adminer\table', $tables)));
	}

	function move_tables(array $tables, array $views, string $target): bool {
		return apply_queries("ALTER SCHEMA " . idf_escape($target) . " TRANSFER", array_merge($tables, $views));
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array();
		}
		$rows = get_rows(
			"SELECT s.name [Trigger],
CASE WHEN OBJECTPROPERTY(s.id, 'ExecIsInsertTrigger') = 1 THEN 'INSERT'
	WHEN OBJECTPROPERTY(s.id, 'ExecIsUpdateTrigger') = 1 THEN 'UPDATE'
	WHEN OBJECTPROPERTY(s.id, 'ExecIsDeleteTrigger') = 1 THEN 'DELETE' END [Event],
CASE WHEN OBJECTPROPERTY(s.id, 'ExecIsInsteadOfTrigger') = 1 THEN 'INSTEAD OF' ELSE 'AFTER' END [Timing],
c.text
FROM sysobjects s
JOIN syscomments c ON s.id = c.id
WHERE s.xtype = 'TR' AND s.name = " . q($name)
		); // triggers are not schema-scoped
		$return = reset($rows);
		if ($return) {
			$return["Statement"] = preg_replace('~^.+\s+AS\s+~isU', '', $return["text"]); //! identifiers, comments
		}
		return ($return ?: array());
	}

	function triggers(string $table): array {
		$return = array();
		foreach (
			get_rows("SELECT sys1.name,
CASE WHEN OBJECTPROPERTY(sys1.id, 'ExecIsInsertTrigger') = 1 THEN 'INSERT'
	WHEN OBJECTPROPERTY(sys1.id, 'ExecIsUpdateTrigger') = 1 THEN 'UPDATE'
	WHEN OBJECTPROPERTY(sys1.id, 'ExecIsDeleteTrigger') = 1 THEN 'DELETE' END [Event],
CASE WHEN OBJECTPROPERTY(sys1.id, 'ExecIsInsteadOfTrigger') = 1 THEN 'INSTEAD OF' ELSE 'AFTER' END [Timing]
FROM sysobjects sys1
JOIN sysobjects sys2 ON sys1.parent_obj = sys2.id
WHERE sys1.xtype = 'TR' AND sys2.name = " . q($table)) as $row
		) { // triggers are not schema-scoped
			$return[$row["name"]] = array($row["Timing"], $row["Event"]);
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("AFTER", "INSTEAD OF"),
			"Event" => array("INSERT", "UPDATE", "DELETE"),
			"Type" => array("AS"),
		);
	}

	function routine(string $name, string $type): array {
		// sys.sql_modules holds the whole definition, syscomments and INFORMATION_SCHEMA.ROUTINES truncate it to 4000 characters
		$definition = get_val("SELECT m.definition
FROM sys.objects o
JOIN sys.sql_modules m ON m.object_id = o.object_id
WHERE o.schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND o.name = " . q($name) . " AND o.type = " . q($type == "PROCEDURE" ? "P" : "FN"));
		if (!$definition) { // the definition is NULL if the routine is created WITH ENCRYPTION
			return array();
		}
		preg_match('~^((?:[^[]|\[[^]]*])*\s+AS\s+)(?=\S)(.*)\z~isU', $definition, $match); //! comments; (?=\S) - all whitespace with U
		$header = $match[1];
		$return = array("definition" => $match[2], "fields" => array());
		foreach (
			get_rows("SELECT p.name, TYPE_NAME(p.user_type_id) [type], p.max_length, p.precision, p.scale, p.is_output
FROM sys.parameters p
JOIN sys.objects o ON p.object_id = o.object_id
WHERE o.schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND o.name = " . q($name) . "
ORDER BY p.parameter_id") as $row
		) {
			$field_type = $row["type"];
			$length = type_length($field_type, $row);
			$field = array(
				"field" => preg_replace('~^@~', '', $row["name"]), // the parameters are prefixed by @
				"type" => $field_type,
				"length" => $length,
				"full_type" => $field_type . ($length != "" ? "($length)" : ""),
				"null" => true,
				"inout" => ($row["is_output"] ? "OUTPUT" : ""),
				// sys.parameters has the default only for CLR routines, T-SQL allows only a constant or NULL
				"default" => ($row["name"] != "" && preg_match('~' . preg_quote($row["name"], "~") . '\s(?:[^=,(\'@]|\([^)]*\))*=\s*(N?\'(?:[^\']|\'\')*+\'|[-+]?[\w.]+)~i', $header, $match)
					? $match[1]
					: null
				),
			);
			if ($field["field"] == "") {
				$return["returns"] = $field; // the return value of a function has no name
			} else {
				$return["fields"][] = $field;
			}
		}
		return $return;
	}

	function routines(): array {
		// the other routines, e.g. table-valued functions, can't be expressed by the form
		return get_rows("SELECT o.name SPECIFIC_NAME, o.name ROUTINE_NAME,
	CASE o.type WHEN 'P' THEN 'PROCEDURE' ELSE 'FUNCTION' END ROUTINE_TYPE, TYPE_NAME(p.user_type_id) DTD_IDENTIFIER
FROM sys.objects o
LEFT JOIN sys.parameters p ON o.object_id = p.object_id AND p.parameter_id = 0
WHERE o.schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND o.type IN ('P', 'FN')
ORDER BY o.name");
	}

	function routine_languages(): array {
		return array(); // T-SQL routines have no LANGUAGE clause
	}

	function routine_options(string $routine): array {
		return array(); // the characteristics are a part of the header stripped by routine()
	}

	function routine_id(string $name, array $row): string {
		return table($name); // routines are not overloaded
	}

	function schemas(): array {
		return get_vals("SELECT name FROM sys.schemas");
	}

	function get_schema(): string {
		if ($_GET["ns"] != "") {
			return $_GET["ns"];
		}
		return get_val("SELECT SCHEMA_NAME()");
	}

	function set_schema(string $schema, ?Db $connection2 = null): bool {
		$_GET["ns"] = $schema;
		// the default schema is not changed because ALTER USER is permanent, the schema is only checked
		return !!get_val("SELECT 1 FROM sys.schemas WHERE name = " . q($schema), 0, $connection2);
	}

	function schema_comment(string $schema): string {
		return (string) get_val("SELECT CAST(value AS nvarchar(max)) FROM fn_listextendedproperty('MS_Description', 'SCHEMA', " . q($schema) . ", NULL, NULL, NULL, NULL)");
	}

	function set_schema_comment(string $schema, string $comment): bool {
		$property = "@name = N'MS_Description', @level0type = N'Schema', @level0name = " . q($schema);
		return (schema_comment($schema) == "" || queries("EXEC sp_dropextendedproperty $property"))
			&& ($comment == "" || queries("EXEC sp_addextendedproperty $property, @value = " . q($comment)))
		;
	}

	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$status = table_status1($table);
		if (is_view($status)) {
			$view = view($table);
			return "CREATE VIEW " . table($table) . " AS $view[select]";
		}
		$property = "EXEC sp_addextendedproperty @name = N'MS_Description', @level0type = N'Schema', @level0name = " . q(get_schema()) . ", @level1type = N'Table', @level1name = " . q($table);
		$comments = ($status["Comment"] != "" ? ";\n\n$property, @value = " . q($status["Comment"]) : "");
		$fields = array();
		$primary = false;
		foreach (fields($table) as $name => $field) {
			$val = process_field($field, $field);
			if ($val[6]) {
				$primary = true;
			}
			unset($val[5]); // comments are set separately
			if ($field["generated"]) {
				unset($val[1], $val[2]); // a computed column has no type and nullability
			}
			$fields[] = implode("", $val);
			if ($field["comment"] != "") {
				$comments .= ";\n\n$property, @level2type = N'Column', @level2name = " . q($name) . ", @value = " . q($field["comment"]);
			}
		}
		foreach (indexes($table) as $name => $index) {
			if (!$primary || $index["type"] != "PRIMARY") {
				$columns = array();
				foreach ($index["columns"] as $key => $val) {
					$columns[] = idf_escape($val) . ($index["descs"][$key] ? " DESC" : "");
				}
				$name = idf_escape($name);
				$fields[] = ($index["type"] == "INDEX" ? "INDEX $name" : "CONSTRAINT $name " . ($index["type"] == "UNIQUE" ? "UNIQUE" : "PRIMARY KEY")) . " (" . implode(", ", $columns) . ")";
			}
		}
		foreach (driver()->checkConstraints($table) as $name => $check) {
			$fields[] = "CONSTRAINT " . idf_escape($name) . " CHECK ($check)";
		}
		return "CREATE TABLE " . table($table) . " (\n\t" . implode(",\n\t", $fields) . "\n)$comments";
	}

	function foreign_keys_sql(string $table): string {
		$fields = array();
		foreach (foreign_keys($table) as $foreign) {
			$fields[] = ltrim(format_foreign_key($foreign));
		}
		return ($fields ? "ALTER TABLE " . table($table) . " ADD\n\t" . implode(",\n\t", $fields) . ";\n\n" : "");
	}

	function truncate_sql(string $table): string {
		return "TRUNCATE TABLE " . table($table);
	}

	function use_sql(string $database, string $style = ""): string {
		return "USE " . idf_escape($database);
	}

	/** Get SQL commands creating the exported schema
	* @param 'DROP+CREATE'|'CREATE' $style
	*/
	function use_schema_sql(string $schema, string $style): string {
		// there is nothing like search_path to select the schema, the names are qualified
		// CREATE SCHEMA must be the only command in a batch and it has no IF NOT EXISTS, dbo exists always
		$name = idf_escape($schema);
		$create = "EXEC(" . q("CREATE SCHEMA $name") . ")";
		$comment = schema_comment($schema);
		if ($comment != "") {
			// sp_addextendedproperty fails if the comment exists so it is set only in a new schema; no semicolons inside the block which the import would split
			$create = "BEGIN\n$create\nEXEC sp_addextendedproperty @name = N'MS_Description', @level0type = N'Schema', @level0name = " . q($schema) . ", @value = " . q($comment) . "\nEND";
		}
		return ($style == "DROP+CREATE" ? "DROP SCHEMA IF EXISTS $name;\n" : "") . "IF SCHEMA_ID(" . q($schema) . ") IS NULL $create";
	}

	function trigger_sql(string $table): string {
		$return = "";
		foreach (triggers($table) as $name => $trigger) {
			$return .= create_trigger(" ON " . table($table), trigger($name, $table)) . ";";
		}
		return $return;
	}

	function convert_field(array $field) {
		if ($field["type"] == "timestamp") {
			// rowversion as 0x and 16 hexadecimal digits, style 1 is ignored without converting to binary first
			return "CONVERT(varchar(18), CONVERT(binary(8), " . idf_escape($field["field"]) . "), 1)";
		}
	}

	function unconvert_field(array $field, string $return): string {
		return ($field["type"] == "timestamp" ? "CONVERT(binary(8), $return, 1)" : $return);
	}

	function support(string $feature): bool {
		return preg_match(
			'~^(check|comment|columns|database|drop_col|dump|fast_status|indexes|descidx|procedure|routine|routine_default|scheme|sql|table|transaction_ddl|trigger|view|view_trigger)$~',
			$feature
		);
	}
}

?>
<?php
add_driver("oracle", "Oracle");

if (isset($_GET["oracle"])) {
	define('Adminer\DRIVER', "oracle");

	/** Join the server name to the Easy Connect syntax: host:port/service
	* @param Server $server
	*/
	function easy_connect(array $server): string {
		return url_host($server["host"]) . ($server["port"] != "" ? ":$server[port]" : "") . $server["path"];
	}

	if (extension_loaded("oci8") && $_GET["ext"] != "pdo") {
		class Db extends SqlDb {
			public $extension = "OCI8";
			/** @var int */ public $error_offset = 0; // byte offset of the last error in the query, PDO_OCI doesn't report it
			public $timeout = 0; // seconds, limits the next query only
			private $link, $transaction = false;
			private $query_timeout = 0; // milliseconds set by timeout(), limits all queries

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$this->link = @oci_new_connect($username, $password, easy_connect($server), "AL32UTF8");
				if ($this->link) {
					$this->server_info = oci_server_version($this->link);
					return '';
				}
				$error = oci_error();
				return ($error ? $error["message"] : lang(33)); // oci_error() returns false if the client library is not set up
			}

			function quote(string $string): string {
				return "'" . str_replace("'", "''", $string) . "'";
			}

			function select_db(string $database) {
				return $this->query("ALTER SESSION SET CURRENT_SCHEMA = " . idf_escape($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$result = oci_parse($this->link, $query);
				$this->error = "";
				$this->error_offset = 0;
				if (!$result) {
					$error = oci_error($this->link);
					$this->errno = $error["code"];
					$this->error = $error["message"];
					return false;
				}
				$timeout = $this->timeout;
				$query_timeout = $this->query_timeout; // timeout() overwrites it
				if ($timeout) {
					$this->timeout = 0;
					$this->timeout(1000 * $timeout);
				}
				$errors = array();
				$return = adminer()->executeQuery($query, function () use ($result, &$errors) {
					$errors = php_errors(function () use ($result, &$return) {
						$return = oci_execute($result, ($this->transaction ? OCI_NO_AUTO_COMMIT : OCI_COMMIT_ON_SUCCESS));
					});
					return $return;
				});
				if ($timeout) {
					$this->timeout($query_timeout);
				}
				if ($errors) {
					$this->error = end($errors);
				}
				if (!$return) {
					$error = oci_error($result);
					$this->error_offset = ($error ? $error["offset"] : 0);
				}
				if ($return) {
					if (oci_num_fields($result)) {
						return new Result($result);
					}
					$this->affected_rows = oci_num_rows($result);
					oci_free_statement($result);
				}
				return $return;
			}

			function timeout(int $ms): bool {
				$this->query_timeout = $ms;
				return function_exists('oci_set_call_timeout') && oci_set_call_timeout($this->link, $ms); // available since PHP 7.2.13
			}

			function inTransaction(): bool {
				return $this->transaction;
			}

			function begin(): bool {
				$this->transaction = true; // the first command starts the transaction, oci_execute() only must not commit it
				return true;
			}

			function commit(): bool {
				return $this->end_transaction($this->transaction_command("COMMIT", 'oci_commit'));
			}

			function rollback(): bool {
				return $this->end_transaction($this->transaction_command("ROLLBACK", 'oci_rollback')); // succeeds also without a transaction
			}

			/** Send a transaction command by the API
			* @param callable(resource): bool $function
			*/
			private function transaction_command(string $query, callable $function): bool {
				return adminer()->executeQuery($query, function () use ($function) {
					return @$function($this->link);
				});
			}

			/** Store the error of commit or rollback */
			private function end_transaction(bool $return): bool {
				$this->transaction = false; // a failed commit rolls the transaction back
				if (!$return) {
					$error = oci_error($this->link);
					$this->errno = $error["code"];
					$this->error = $error["message"];
				}
				return $return;
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 1;

			function __construct($result) {
				$this->result = $result;
			}

			private function convert($row) {
				foreach ((array) $row as $key => $val) {
					if (is_a($val, 'OCILob') || is_a($val, 'OCI-Lob')) {
						$row[$key] = $val->load();
					}
				}
				return $row;
			}

			function fetch_assoc() {
				return $this->convert(oci_fetch_assoc($this->result));
			}

			function fetch_row() {
				return $this->convert(oci_fetch_row($this->result));
			}

			function fetch_field(): \stdClass {
				$column = $this->offset++;
				$return = new \stdClass;
				$return->name = oci_field_name($this->result, $column);
				$type = oci_field_type($this->result, $column);
				$return->native_type = idx(array(100 => "binary_float", "binary_double"), $type, $type); // oci_field_type() returns the code instead of the name for these
				return $return;
			}
		}

	} elseif (extension_loaded("pdo_oci")) {
		class Db extends PdoDb {
			public $extension = "PDO_OCI";
			public $timeout = 0; // seconds, limits the next query only
			private $query_timeout = 0; // milliseconds set by timeout(), limits all queries

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				return $this->dsn("oci:dbname=//" . easy_connect($server) . ";charset=AL32UTF8", $username, $password);
			}

			function select_db(string $database) {
				return $this->query("ALTER SESSION SET CURRENT_SCHEMA = " . idf_escape($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$timeout = $this->timeout;
				if (!$timeout) {
					return parent::query($query, $unbuffered);
				}
				$query_timeout = $this->query_timeout; // timeout() overwrites it
				$this->timeout = 0;
				$this->timeout(1000 * $timeout);
				$return = parent::query($query, $unbuffered);
				$this->timeout($query_timeout);
				return $return;
			}

			function timeout(int $ms): bool {
				$this->query_timeout = $ms;
				return $this->pdo->setAttribute(1004, $ms); // 1004 - PDO::OCI_ATTR_CALL_TIMEOUT available since PHP 8.0
			}
		}

	}



	class Driver extends SqlDriver {
		static $extensions = array("OCI8", "PDO_OCI");
		static $jush = "oracle";

		static $serverPath = true; // the service name in the Easy Connect syntax

		public $insertFunctions = array( //! no parentheses
			"date" => "current_date",
			"timestamp" => "current_timestamp",
		);
		public $editFunctions = array(
			"number|float|double" => "+/-",
			"date|timestamp" => "+ interval/- interval",
			"char|clob" => "||",
		);

		public $functions = array("length", "lower", "round", "upper");
		public $grouping = array("avg", "count", "count distinct", "max", "min", "sum");

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "LIKE", "LIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT IN", "IS NOT NULL", "SQL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			$connection = parent::connect($server, $username, $password);
			if (is_object($connection)) {
				$connection->query("ALTER SESSION SET CURSOR_SHARING = FORCE" // convert the literals to binds so that a dictionary query compiled for one table is reused for the others
					. " NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'" // the ISO date and time formats sent by the edit form and import
					. " NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF'"
					. " NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF TZH:TZM'");
			}
			return $connection;
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array(
				lang(36) => array("number" => 38, "binary_float" => 12, "binary_double" => 21),
				lang(37) => array("date" => 19, "timestamp" => 29, "interval year" => 12, "interval day" => 28), //! year(), day() to second()
				lang(38) => array("char" => 2000, "varchar2" => 4000, "nchar" => 2000, "nvarchar2" => 4000, "clob" => 4294967295, "nclob" => 4294967295),
				lang(39) => array("raw" => 2000, "long raw" => 2147483648, "blob" => 4294967295, "bfile" => 4294967296),
				lang(41) => array("sdo_geometry" => 0),
			);
		}

		//! support empty $set in insert()

		function begin() {
			return $this->conn->begin(); // there is no command starting a transaction to print
		}

		function slowQuery(string $query, int $timeout) {
			$this->conn->timeout = $timeout;
			return $query;
		}

		function convertSearch(string $idf, array $val, array $field): string {
			$type = $field["type"];
			$pattern = strpos($val["op"], "LIKE") !== false;
			if ($type == "xmltype") {
				return "XMLSERIALIZE(CONTENT $idf AS VARCHAR2(4000))";
			}
			if ($type == "json") {
				return "JSON_SERIALIZE($idf)"; // TO_CHAR() doesn't accept JSON
			}
			if (preg_match('~^(date|timestamp)~', $type)) {
				return "TO_CHAR($idf, 'YYYY-MM-DD HH24:MI:SS')"; // the session format is not the searched one
			}
			if (preg_match('~char~', $type) || (preg_match('~clob~', $type) && $pattern)) {
				return $idf; // LIKE works on a LOB, the comparison operators don't
			}
			return (!$pattern && preg_match(number_type(), $type) ? $idf : "TO_CHAR($idf)");
		}

		function quoteBinary(string $s): string {
			return "HEXTORAW(" . q(bin2hex($s)) . ")"; //! the literal is limited to 4000 characters
		}

		function typeName(\stdClass $field): string {
			return strtolower(parent::typeName($field)); // OCI8 and PDO_OCI report the type names in upper case
		}

		function errorLine(string $query): int {
			$offset = (isset($this->conn->error_offset) ? $this->conn->error_offset : 0); // only OCI8 reports it
			return ($offset ? substr_count($query, "\n", 0, min($offset, strlen($query))) + 1 : 0);
		}

		function tableHelp(string $name, bool $is_view = false) {
			if (DB == "SYS") {
				// V$SESSION is a public synonym of SYS.V_$SESSION, GV$ views are documented together with V$
				if (preg_match('~^G?V_\$(.+)~', $name, $match)) {
					return "refrn/V-$match[1].html";
				}
				if (preg_match('~^(ALL|DBA|USER)_~', $name)) {
					return "refrn/$name.html";
				}
			}
		}

		function select(string $table, array $select, array $where, array $group, array $order = array(), int $limit = 1, ?int $page = 0, bool $print = false) {
			// fetching a row with a raw object column fails (ORA-00932) so unlike in MySQL, the conversions appended next to * don't help - * must be expanded to convert the objects in SQL
			if (in_array("*", $select)) {
				$convert = array();
				$found = false;
				foreach (fields($table) as $name => $field) {
					$as = convert_field($field);
					$found = ($found || $as);
					$convert[] = ($as ? "$as AS " : "") . idf_escape($name);
				}
				if ($found) {
					$select = $convert; // also drops the appended conversions, their aliases would collide in the subquery added by limit()
				}
			}
			return parent::select($table, $select, $where, $group, $order, $limit, $page, $print);
		}

		function allFields(): array {
			$return = array();
			// no filter to tables and views - it only excludes rare clusters and slows the query down threefold
			$rows = get_rows('SELECT c.table_name "tab", c.column_name "field", c.data_type "type", c.nullable "nullable",
	c.data_precision "precision", c.data_scale "scale", c.char_col_decl_length "char_length"
FROM all_tab_columns c
WHERE ' . where_owner("c.owner") . '
ORDER BY c.table_name, c.column_id', $this->conn);
			foreach ($rows as $row) {
				$length = ($row["precision"] == "" && $row["scale"] != "" ? "*" : $row["precision"]) . ",$row[scale]"; // INTEGER is NUMBER(*,0)
				$row["length"] = (strpos($row["type"], "(") ? "" : ($length == "," ? $row["char_length"] : $length));
				$row["type"] = strtolower($row["type"]);
				$row["null"] = ($row["nullable"] == "Y");
				$return[$row["tab"]][] = $row;
			}
			return $return;
		}
	}



	function idf_escape(string $idf): string {
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table(string $idf): string {
		return idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		// oracle_maintained skips the internal schemas, the column is available since Oracle 12.1
		$return = get_vals("SELECT username FROM all_users WHERE oracle_maintained = 'N' ORDER BY 1");
		return ($return ?: get_vals("SELECT username FROM all_users ORDER BY 1"));
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return ($offset ? " * FROM (SELECT t.*, rownum AS rnum FROM (SELECT $query$where) t WHERE rownum <= " . ($limit + $offset) . ") WHERE rnum > $offset"
			: ($limit ? " * FROM (SELECT $query$where) WHERE rownum <= " . ($limit + $offset)
			: " $query$where"
		));
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return " $query$where"; //! limit
	}

	function db_collation(string $db, array $collations): string {
		static $return; // the character set is common to all schemas, the database list asks for each one
		if ($return === null) {
			$return = get_val("SELECT value FROM nls_database_parameters WHERE parameter = 'NLS_CHARACTERSET'");
		}
		return $return;
	}

	function logged_user(): string {
		return get_val("SELECT USER FROM DUAL");
	}

	function where_owner(string $owner = "owner"): string {
		return "$owner = " . q(DB); // an empty DB matches no object
	}

	function views_table(string $columns): string {
		return "(SELECT $columns FROM all_views WHERE " . where_owner() . ")";
	}

	// all_objects is much faster than all_tables, which digs into segments and statistics (hundreds of ms on an idle XE)
	// a materialized view has a container table of the same name so including 'TABLE' and 'VIEW' matches all_tables UNION all_views
	function objects_table(): string {
		return "(SELECT object_name, DECODE(object_type, 'VIEW', 'view', 'table') object_type FROM all_objects WHERE " . where_owner() . " AND object_type IN ('TABLE', 'VIEW'))";
	}

	function tables_list(): array {
		return get_key_vals("SELECT * FROM " . objects_table() . " ORDER BY 1");
	}

	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			$return[$db] = get_val("SELECT COUNT(*) FROM all_objects WHERE object_type IN ('TABLE', 'VIEW') AND owner = " . q($db));
		}
		return $return;
	}

	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$search = q($name);
		if ($fast || $name != "") {
			// sizes and rows are displayed only in the list of all tables; compiling the user_segments query costs ~750 ms after an instance restart
			foreach (get_rows('SELECT object_name "Name", object_type "Engine" FROM ' . objects_table() . ($name != "" ? " WHERE object_name = $search" : "") . ' ORDER BY 1') as $row) {
				$return[$row["Name"]] = $row;
			}
			return $return;
		}
		foreach (
			// sizes are available only for segments of the current user
			get_rows('SELECT t.table_name "Name", \'table\' "Engine", s.bytes "Data_length", i.bytes "Index_length", t.num_rows "Rows"
FROM all_tables t
LEFT JOIN (SELECT segment_name, SUM(bytes) bytes FROM user_segments WHERE segment_type LIKE \'TABLE%\' GROUP BY segment_name) s ON s.segment_name = t.table_name
LEFT JOIN (SELECT i.table_name, SUM(s.bytes) bytes FROM user_indexes i
	JOIN user_segments s ON s.segment_name = i.index_name AND s.segment_type LIKE \'INDEX%\' GROUP BY i.table_name) i ON i.table_name = t.table_name
WHERE ' . where_owner("t.owner") . "
UNION SELECT view_name, 'view', 0, 0, 0 FROM " . views_table("view_name") . "
ORDER BY 1") as $row
		) {
			$return[$row["Name"]] = $row;
		}
		// a partitioned index has status N/A, its partitions have their own
		foreach (
			get_vals("SELECT table_name FROM all_indexes ai WHERE " . where_owner("table_owner") . " AND (status = 'UNUSABLE'
	OR EXISTS (SELECT 1 FROM all_ind_partitions aip WHERE aip.index_owner = ai.owner AND aip.index_name = ai.index_name AND aip.status = 'UNUSABLE')
	OR EXISTS (SELECT 1 FROM all_ind_subpartitions ais WHERE ais.index_owner = ai.owner AND ais.index_name = ai.index_name AND ais.status = 'UNUSABLE'))") as $table
		) {
			if ($return[$table]) { // don't create an entry for an object not listed above
				$return[$table]["invalid_index"] = "1";
			}
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return $table_status["Engine"] == "view";
	}

	function fk_support(array $table_status): bool {
		return true;
	}

	function fields(string $table): array {
		$return = array();
		$identity = null;
		$primary = array();
		foreach (table_constraints($table) as $constraint) {
			if ($constraint["type"] == "P") {
				$primary = $constraint["columns"];
			}
		}
		foreach (get_rows("SELECT * FROM all_tab_columns WHERE table_name = " . q($table) . " AND " . where_owner() . " ORDER BY column_id") as $row) {
			$type = $row["DATA_TYPE"];
			$length = ($row["DATA_PRECISION"] == "" && $row["DATA_SCALE"] != "" ? "*" : $row["DATA_PRECISION"]) . ",$row[DATA_SCALE]"; // INTEGER is NUMBER(*,0)
			if ($length == ",") {
				$length = ($type == "RAW" ? $row["DATA_LENGTH"] : (preg_match('~CHAR~', $type) ? $row["CHAR_COL_DECL_LENGTH"] : "")); // CLOB reports 4000
				if ($row["CHAR_USED"] == "C" && preg_match('~^(VARCHAR2|CHAR)$~', $type)) {
					$length = "$row[CHAR_LENGTH] CHAR"; // the declared length is in bytes, NVARCHAR2 and NCHAR are always in characters
				}
			} elseif (strpos($type, "(")) {
				$length = ""; // the type includes the precision, e.g. TIMESTAMP(6) WITH TIME ZONE
			}
			$default = $row["DATA_DEFAULT"];
			$default_sql = false;
			if ($default !== null) {
				$default = rtrim($default); // Oracle pads the default by a space
				if (preg_match("~^'(?:[^']|'')*'\$~s", $default)) {
					$default = idf_unescape($default); // a string is stored as a quoted literal
				} elseif (preg_match('~^NULL$~i', $default)) {
					$default = null;
				} else {
					$default_sql = !is_numeric($default);
				}
			}
			if ($row["IDENTITY_COLUMN"] == "YES") {
				if ($identity === null) { // all_tab_identity_cols exists only since Oracle 12c, which introduced identity columns
					$identity = get_key_vals("SELECT column_name, generation_type FROM all_tab_identity_cols WHERE table_name = " . q($table) . " AND " . where_owner());
				}
				$default = "GENERATED " . $identity[$row["COLUMN_NAME"]] . ($row["DEFAULT_ON_NULL"] == "YES" ? " ON NULL" : "") . " AS IDENTITY"; // instead of the internal sequence
			}
			$privileges = array("insert" => 1, "select" => 1, "update" => 1, "order" => 1);
			if ($row["DATA_TYPE_OWNER"] == "" || $type == "XMLTYPE") { // an object type, e.g. SDO_GEOMETRY, can't be compared with a string
				$privileges["where"] = 1;
			}
			$return[$row["COLUMN_NAME"]] = array(
				"field" => $row["COLUMN_NAME"],
				"full_type" => $type . ($length ? "($length)" : ""),
				"type" => strtolower($type),
				"length" => $length,
				"default" => $default,
				"default_sql" => ($default_sql && $row["IDENTITY_COLUMN"] != "YES"),
				"null" => ($row["NULLABLE"] == "Y"),
				"auto_increment" => ($row["IDENTITY_COLUMN"] == "YES"),
				//! "collation" => $row["CHARACTER_SET_NAME"],
				"privileges" => $privileges,
				//! "comment" => $row["Comment"],
				"primary" => in_array($row["COLUMN_NAME"], $primary),
			);
		}
		return $return;
	}

	/** Get the primary, unique and referential constraints of the table with their columns in position order
	* @return array<string, array{type: string, columns: list<string>, r_owner: string, r_constraint: string, delete_rule: string}>
	*/
	function table_constraints(string $table, ?Db $connection2 = null): array {
		// one statement shape for both indexes() and foreign_keys() - every statement over all_constraints takes ~0.5 s to compile after a restart of the server
		static $cache = array(); // pages call both indexes() and foreign_keys()
		if (!$connection2 && isset($cache[$table])) {
			return $cache[$table];
		}
		$return = array();
		foreach (
			get_rows('SELECT c.constraint_name "name", c.constraint_type "type", c.r_owner "r_owner", c.r_constraint_name "r_constraint", c.delete_rule "delete_rule", cc.column_name "column"
FROM all_constraints c
JOIN all_cons_columns cc ON cc.owner = c.owner AND cc.constraint_name = c.constraint_name
WHERE c.constraint_type IN (\'P\', \'U\', \'R\') AND ' . where_owner("c.owner") . " AND c.table_name = " . q($table) . '
ORDER BY cc.position', $connection2) as $row
		) {
			$name = $row["name"];
			$return[$name]["type"] = $row["type"];
			$return[$name]["r_owner"] = $row["r_owner"];
			$return[$name]["r_constraint"] = $row["r_constraint"];
			$return[$name]["delete_rule"] = $row["delete_rule"];
			$return[$name]["columns"][] = $row["column"];
		}
		if (!$connection2) {
			$cache[$table] = $return;
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$return = array();
		$constraints = array();
		$partitioned = array();
		foreach (table_constraints($table, $connection2) as $name => $constraint) {
			$constraints[$name] = $constraint["type"];
		}
		foreach (
			get_rows("SELECT aic.*, atc.data_default, ai.status, ai.partitioned
FROM all_ind_columns aic
JOIN all_indexes ai ON ai.owner = aic.index_owner AND ai.index_name = aic.index_name
LEFT JOIN all_tab_cols atc ON aic.column_name = atc.column_name AND aic.table_name = atc.table_name AND aic.index_owner = atc.owner
WHERE aic.table_name = " . q($table) . " AND " . where_owner("aic.table_owner") . "
ORDER BY aic.column_position", $connection2) as $row
		) {
			$index_name = $row["INDEX_NAME"];
			$column_name = $row["DATA_DEFAULT"];
			$column_name = ($column_name ? trim($column_name, '"') : $row["COLUMN_NAME"]); // trim - possibly wrapped in quotes but never contains quotes inside
			$type = idx($constraints, $index_name);
			$return[$index_name]["type"] = ($type == "P" ? "PRIMARY" : ($type == "U" ? "UNIQUE" : "INDEX"));
			$return[$index_name]["invalid"] = ($row["STATUS"] == "UNUSABLE");
			$return[$index_name]["columns"][] = $column_name;
			$return[$index_name]["lengths"][] = ($row["CHAR_LENGTH"] && $row["CHAR_LENGTH"] != $row["COLUMN_LENGTH"] ? $row["CHAR_LENGTH"] : null);
			$return[$index_name]["descs"][] = ($row["DESCEND"] && $row["DESCEND"] == "DESC" ? '1' : null);
			if ($row["PARTITIONED"] == "YES") {
				$partitioned[$index_name] = q($index_name);
			}
		}
		if ($partitioned) {
			// a partitioned index has status N/A, its partitions have their own; EXISTS over them in the query above took ~0.3 s each to compile
			$in = where_owner("index_owner") . " AND index_name IN (" . implode(", ", $partitioned) . ") AND status = 'UNUSABLE'";
			foreach (get_rows("SELECT index_name FROM all_ind_partitions WHERE $in UNION SELECT index_name FROM all_ind_subpartitions WHERE $in", $connection2) as $row) {
				$return[$row["INDEX_NAME"]]["invalid"] = true;
			}
		}
		uasort($return, function ($a, $b) {
			// the constraint indexes first as the removed ORDER BY ac.constraint_type did, the callers pick the first usable index
			$order = array("PRIMARY" => 0, "UNIQUE" => 1, "INDEX" => 2);
			return $order[$a["type"]] - $order[$b["type"]];
		});
		return $return;
	}

	function view(string $name): array {
		$rows = get_rows('SELECT text "select" FROM ' . views_table("view_name, text") . ' WHERE view_name = ' . q($name));
		return ($rows ? $rows[0] : array());
	}

	function collations(): array {
		return array(); //!
	}

	function information_schema(string $db, string $schema = ""): bool {
		return in_array($schema != "" ? $schema : $db, array("INFORMATION_SCHEMA", "SYS", "SYSTEM"));
	}

	function error(): string {
		return h(connection()->error); //! highlight sqltext from offset
	}

	function explain(Db $connection, string $query) {
		$connection->query("EXPLAIN PLAN FOR $query");
		return $connection->query("SELECT * FROM plan_table");
	}

	function found_rows(array $table_status, array $where) {
	}

	function auto_increment(): string {
		return "";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = $drop = array();
		$orig_fields = ($table ? fields($table) : array());
		foreach ($fields as $field) {
			$val = $field[1];
			if ($val && $field[0] != "" && idf_escape($field[0]) != $val[0]) {
				queries("ALTER TABLE " . table($table) . " RENAME COLUMN " . idf_escape($field[0]) . " TO $val[0]");
			}
			$orig_field = $orig_fields[$field[0]];
			if ($val && $orig_field) {
				$old = process_field($orig_field, $orig_field);
				if (array_slice($val, 1) == array_slice($old, 1)) {
					continue; // only renamed above, MODIFY of the same type fails e.g. in CLOB
				}
				if ($val[2] == $old[2]) {
					$val[2] = "";
				}
			}
			if ($val) {
				list($val[2], $val[3]) = array($val[3], $val[2]); // Oracle expects DEFAULT before NOT NULL
				$alter[] = ($table != "" ? ($field[0] != "" ? "MODIFY (" : "ADD (") : "  ") . implode($val) . ($table != "" ? ")" : "");
			} else {
				$drop[] = idf_escape($field[0]);
			}
		}
		$alter = array_merge($alter, $foreign);
		if ($table == "") {
			return queries("CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)");
		}
		return (!$alter || queries("ALTER TABLE " . table($table) . "\n" . implode("\n", $alter)))
			&& (!$drop || queries("ALTER TABLE " . table($table) . " DROP (" . implode(", ", $drop) . ")"))
			&& ($table == $name || queries("ALTER TABLE " . table($table) . " RENAME TO " . table($name)))
		;
	}

	function alter_indexes(string $table, $alter) {
		$drop = array();
		$queries = array();
		foreach ($alter as $val) {
			if ($val[0] != "INDEX") {
				$val[2] = preg_replace('~ DESC$~', '', $val[2]);
				$create = ($val[2] == "DROP"
					? "\nDROP CONSTRAINT " . idf_escape($val[1])
					: "\nADD" . ($val[1] != "" ? " CONSTRAINT " . idf_escape($val[1]) : "") . " $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . "(" . implode(", ", $val[2]) . ")"
				);
				array_unshift($queries, "ALTER TABLE " . table($table) . $create);
			} elseif ($val[2] == "DROP") {
				$drop[] = idf_escape($val[1]);
			} else {
				$queries[] = "CREATE INDEX " . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_")) . " ON " . table($table) . " (" . implode(", ", $val[2]) . ")";
			}
		}
		if ($drop) {
			array_unshift($queries, "DROP INDEX " . implode(", ", $drop));
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function foreign_keys(string $table): array {
		$return = array();
		$targets = array();
		foreach (table_constraints($table) as $name => $constraint) {
			if ($constraint["type"] == "R") {
				$return[$name] = array(
					"source" => $constraint["columns"],
					"target" => array(),
					"on_delete" => $constraint["delete_rule"],
					"on_update" => null,
				);
				$targets[$name] = array($constraint["r_owner"], $constraint["r_constraint"]);
			}
		}
		if ($targets) {
			$where = array();
			foreach ($targets as $target) {
				$where[] = "(owner = " . q($target[0]) . " AND constraint_name = " . q($target[1]) . ")";
			}
			foreach (get_rows("SELECT owner, constraint_name, table_name, column_name FROM all_cons_columns WHERE " . implode(" OR ", array_unique($where)) . " ORDER BY position") as $row) {
				foreach ($targets as $name => $target) {
					if ($target == array($row["OWNER"], $row["CONSTRAINT_NAME"])) {
						$return[$name]["db"] = ($row["OWNER"] == DB ? "" : $row["OWNER"]); // the other drivers leave the current database empty
						$return[$name]["table"] = $row["TABLE_NAME"];
						$return[$name]["target"][] = $row["COLUMN_NAME"];
					}
				}
			}
		}
		return $return;
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array();
		}
		$rows = get_rows('SELECT trigger_name "Trigger", trigger_type "Type", triggering_event "Event", trigger_body "Statement"
FROM all_triggers
WHERE trigger_name = ' . q($name) . " AND " . where_owner());
		$return = reset($rows);
		if ($return) {
			$type = $return["Type"]; // e.g. 'BEFORE STATEMENT', 'AFTER EACH ROW', 'INSTEAD OF', 'COMPOUND'
			$return["Timing"] = (preg_match('~^(BEFORE|AFTER|INSTEAD OF)~', $type, $match) ? $match[1] : $type);
			$return["Type"] = (preg_match('~EACH ROW~', $type) || $type == "INSTEAD OF" ? "FOR EACH ROW" : "");
		}
		return ($return ?: array());
	}

	function triggers(string $table): array {
		$return = array();
		foreach (get_rows("SELECT trigger_name, trigger_type, triggering_event FROM all_triggers WHERE table_name = " . q($table) . " AND " . where_owner()) as $row) {
			$return[$row["TRIGGER_NAME"]] = array(preg_replace('~ (STATEMENT|EACH ROW)$~', '', $row["TRIGGER_TYPE"]), $row["TRIGGERING_EVENT"]);
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER", "INSTEAD OF"),
			"Event" => array("INSERT", "UPDATE", "DELETE", "INSERT OR UPDATE", "INSERT OR DELETE", "UPDATE OR DELETE", "INSERT OR UPDATE OR DELETE"), //! UPDATE OF columns
			"Type" => array("FOR EACH ROW", ""), // a statement level trigger has no clause
		);
	}

	function truncate_tables(array $tables): bool {
		return apply_queries("TRUNCATE TABLE", $tables);
	}

	function drop_views(array $views) {
		return apply_queries("DROP VIEW", $views);
	}

	function drop_tables(array $tables) {
		return apply_queries("DROP TABLE", $tables);
	}

	function last_id($result): string {
		return "0"; //!
	}

	function create_database(string $db, string $collation) {
		// a schema-only account, available since Oracle 18c; the quota is charged to the owner so the new schema needs it
		$return = queries("CREATE USER " . idf_escape($db) . " NO AUTHENTICATION");
		return ($return ? queries("GRANT UNLIMITED TABLESPACE TO " . idf_escape($db)) : $return);
	}

	function drop_databases(array $databases): bool {
		$return = true;
		foreach ($databases as $db) {
			$return = !!queries("DROP USER " . idf_escape($db) . " CASCADE") && $return;
		}
		return $return;
	}

	function rename_database(string $name, string $collation): bool {
		return !!queries("ALTER USER " . idf_escape(DB) . " RENAME TO " . idf_escape($name)); // Oracle reports ORA-03001: unimplemented feature
	}

	function show_variables(): array {
		return get_rows('SELECT name, display_value FROM v$parameter');
	}

	function show_status(): array {
		$return = array();
		$rows = get_rows('SELECT * FROM v$instance');
		foreach (reset($rows) as $key => $val) {
			$return[] = array($key, $val);
		}
		return $return;
	}

	function process_list(): array {
		return get_rows('SELECT
	sess.process AS "process",
	sess.username AS "user",
	sess.schemaname AS "schema",
	sess.status AS "status",
	sess.wait_class AS "wait_class",
	sess.seconds_in_wait AS "seconds_in_wait",
	sql.sql_text AS "sql_text",
	sess.machine AS "machine",
	sess.port AS "port"
FROM v$session sess
LEFT JOIN v$sql sql ON sql.sql_id = sess.sql_id
WHERE sess.type = \'USER\'
ORDER BY PROCESS
');
	}

	function convert_field(array $field) {
		if ($field["type"] == "sdo_geometry") {
			return "SDO_UTIL.TO_WKTGEOMETRY(" . idf_escape($field["field"]) . ")";
		}
	}

	function unconvert_field(array $field, string $return): string {
		return ($field["type"] == "sdo_geometry" ? "SDO_UTIL.FROM_WKTGEOMETRY($return)" : $return);
	}

	function support(string $feature): bool {
		return preg_match('~^(columns|database|drop_col|fast_status|indexes|descidx|processlist|sql|status|table|trigger|variables|view|view_trigger)$~', $feature);
	}
}

?>
<?php
// any method change in this file should be transferred to editor/include/adminer.inc.php

/** Default Adminer plugin; it should call methods via adminer()->f() instead of $this->f() to give chance to other plugins */
class Adminer {
	/** @var Adminer|Plugins|null */ static $instance;
	/** @visibility protected(set) */ public string $error = ''; // HTML

	/** Name in title and navigation
	* @return string HTML code
	*/
	function name(): string {
		return "<a href='https://www.adminer.org/'" . target_blank() . " id='h1'><img src='" . h(preg_replace("~\\?.*~", "", ME) . "?file=logo.svg&version=6.3.4+9812f6ee") . "' width='24' height='24' alt='' id='logo'>Adminer</a>";
	}

	/** Connection parameters
	* @return array{string, string, string}
	*/
	function credentials(): array {
		return array(SERVER, $_GET["username"], get_password());
	}

	/** Get SSL connection options
	* @return string[]|void
	*/
	function connectSsl() {
	}

	/** Get key used for permanent login
	* @return string cryptic string which gets combined with password or '' in case of an error
	*/
	function permanentLogin(bool $create = false): string {
		return password_file($create);
	}

	/** Return key used to group brute force attacks; behind a reverse proxy, you want to return the last part of X-Forwarded-For */
	function bruteForceKey(): string {
		return $_SERVER["REMOTE_ADDR"];
	}

	/** Decide whether to require the CSRF token when logging in, a form on another website doesn't have it */
	function verifyLoginToken(): bool {
		return true;
	}

	/** Get server name displayed in breadcrumbs
	* @return string HTML code or null
	*/
	function serverName(?string $server): string {
		return h($server);
	}

	/** Identifier of selected database */
	function database(): ?string {
		// should be used everywhere instead of DB
		return DB;
	}

	/** Get list of databases
	* @return list<string>
	*/
	function databases(bool $flush = true): array {
		return get_databases($flush);
	}

	/** Print links after list of plugins */
	function pluginsLinks(): void {
	}

	/** Operators used in select
	* @param ?TableStatus $tableStatus null in the search through all tables
	* @return list<string> operators
	*/
	function operators(?array $tableStatus = null): array {
		return driver()->operators($tableStatus);
	}

	/** Get list of schemas
	* @return list<string>
	*/
	function schemas(): array {
		$return = schemas();
		if ($_GET["ns"] != "" && !in_array($_GET["ns"], $return)) {
			array_unshift($return, $_GET["ns"]);
		}
		return $return;
	}

	/** Specify limit for waiting on some slow queries like DB list
	* @return float number of seconds
	*/
	function queryTimeout(): float {
		return 2;
	}

	/** Called after connecting and selecting a database */
	function afterConnect(): void {
	}

	/** Headers to send before HTML output */
	function headers(): void {
	}

	/** Get Content Security Policy headers
	* @param list<string[]> $csp of arrays with directive name in key, allowed sources in value
	* @return list<string[]> same as $csp
	*/
	function csp(array $csp): array {
		return $csp;
	}

	/** Decide whether to check for a new Adminer version */
	function verifyVersion(): bool {
		return true;
	}

	/** Get HTML code of the donation link in the top right corner, empty string to hide it */
	function donation(): string {
		return "<a href='https://www.adminer.org/donation/'" . target_blank() . " id='donation' title='" . lang(45) . "'>❤️</a>";
	}

	/** Print the script maintaining the service worker */
	function serviceWorker(): void {
		service_worker();
	}

	/** Get the web app manifest allowing to install Adminer as an application, empty array to not offer it
	* @return mixed[]
	*/
	function manifest(): array {
		$host = $_SERVER["HTTP_HOST"] ?: $_SERVER["SERVER_NAME"]; // HTTP_HOST is not sent by HTTP/1.0 clients
		// relative to the manifest served by Adminer itself; ME holds no filename if Adminer is the directory index
		$self = preg_replace('~\?.*~', '', ME) ?: '.';
		return array(
			'name' => "Adminer" . ($host != "" ? " - $host" : ""), // the host distinguishes the applications installed from several servers
			'short_name' => 'Adminer',
			'description' => lang(46),
			'start_url' => $self,
			'scope' => $self, // the same as the scope of the service worker; the default would be the whole directory
			'display' => 'minimal-ui', // to keep the Back button which Adminer relies on
			'icons' => array(array('src' => preg_replace("~\\?.*~", "", ME) . "?file=logo.svg&version=6.3.4+9812f6ee", 'sizes' => 'any', 'type' => 'image/svg+xml')), // https://crbug.com/40925759
		);
	}

	/** Print HTML code inside <head>
	* @param bool $dark dark CSS: false to disable, true to force, null to base on user preferences
	* @return bool true to link favicon.ico
	*/
	function head(?bool $dark = null): bool {
		return true;
	}

	/** Print extra classes in <body class>; must start with a space */
	function bodyClass(): void {
		echo " adminer";
	}

	/** Get URLs of the CSS files
	* @return string[] key is URL, value is either 'light' (supports only light color scheme), 'dark' or '' (both)
	*/
	function css(): array {
		$return = array();
		foreach (array("", "-dark") as $mode) {
			$filename = "adminer$mode.css";
			if (file_exists($filename)) {
				$file = file_get_contents($filename);
				$return["$filename?v=" . crc32($file)] = ($mode
					? "dark"
					: (preg_match('~prefers-color-scheme:\s*dark~', $file) ? '' : 'light')
				);
			}
		}
		return $return;
	}

	/** Print login form */
	function loginForm(): void {
		echo "<table class='layout'>\n";
		// this is matched by compile.php
		echo adminer()->loginFormField(
			'driver',
			'<tr><th id="label-driver">' . lang(47) . '<td>',
			html_select("auth[driver]", SqlDriver::$drivers, DRIVER, on('change', 'loginDriver'), 'label-driver')
		);
		echo adminer()->loginFormField(
			'server',
			'<tr><th id="label-server">' . lang(48) . '<td>',
			"<input name='auth[server]' aria-labelledby='label-server' value='" . h(SERVER) . "' title='" . lang(49) . "' placeholder='localhost' autocapitalize='off'>"
		);
		// this is matched by compile.php
		echo adminer()->loginFormField(
			'username',
			'<tr><th id="label-username">' . lang(50) . '<td>',
			'<input name="auth[username]" id="username" aria-labelledby="label-username" autofocus value="' . h($_GET["username"]) . '" autocomplete="username" autocapitalize="off">'
				. script("fire(qs('#username').form['auth[driver]'], 'change');")
		);
		echo adminer()->loginFormField(
			'password',
			'<tr><th id="label-password">' . lang(51) . '<td>',
			'<input type="password" name="auth[password]" aria-labelledby="label-password" autocomplete="current-password">'
		);
		echo adminer()->loginFormField(
			'db',
			'<tr><th id="label-db">' . lang(17) . '<td>',
			'<input name="auth[db]" aria-labelledby="label-db" value="' . h($_GET["db"]) . '" autocapitalize="off">'
		);
		echo "</table>\n";
		echo "<p><input type='submit' value='" . lang(52) . "'>\n";
		echo checkbox("auth[permanent]", 1, $_COOKIE["adminer_permanent"], lang(53)) . "\n";
	}

	/** Get login form field
	* @param string $heading HTML
	* @param string $value HTML
	*/
	function loginFormField(string $name, string $heading, string $value): string {
		return $heading . $value . "\n";
	}

	/** Authorize the user
	* @return mixed true for success, string for error message, false for unknown error
	*/
	function login(string $login, #[\SensitiveParameter] string $password) {
		if ($password == "") {
			return lang(54) . require_password_link(null);
		}
		if (!Driver::$passwords) {
			return lang(55) . require_password_link($password);
		}
		if (!password_required()) {
			return lang(56) . require_password_link($password);
		}
		return true;
	}

	/** Table caption used in navigation and headings
	* @param TableStatus $tableStatus
	* @return string HTML code, "" to ignore table
	*/
	function tableName(array $tableStatus): string {
		return h($tableStatus["Name"]);
	}

	/** Field caption used in select and edit
	* @param Field|RoutineField $field
	* @param int $order order of column in select
	* @return string HTML code, "" to ignore field
	*/
	function fieldName(array $field, int $order = 0): string {
		$type = $field["full_type"] . ($field["null"] ? " NULL" : "");
		$comment = $field["comment"];
		return '<span title="' . h($type . ($comment != "" ? ($type ? ": " : "") . $comment : '')) . '">' . h($field["field"]) . '</span>';
	}

	/** Get comment of a schema, table, column or routine
	* @param 'SCHEMA'|'TABLE'|'COLUMN'|'PROCEDURE'|'FUNCTION' $type
	* @param ?string $comment null if the driver doesn't return comments
	* @return string HTML code
	*/
	function commentValue(string $type, ?string $comment): string {
		if ($comment == "" || $type == 'SCHEMA' || $type == 'TABLE' || $type == 'COLUMN') {
			return h($comment);
		}
		// routine comments usually hold documentation, e.g. in the MySQL sys schema
		/** Format string as table row */
		$pre_tr = function (string $s, string $cell = 'td'): string {
			return preg_replace('~^~m', '<tr>', preg_replace('~\|~', "<$cell>", preg_replace('~\|$~m', "", rtrim($s))));
		};
		$table = '(\+--[-+]+\+\n)';
		$row = '(\| .* \|\n)';
		return "<pre>\n" . preg_replace_callback(
			"~^$table?$row$table?($row*)$table?~m",
			function ($match) use ($pre_tr) {
				return "<table>\n" . ($match[1] ? "<thead>" . $pre_tr($match[2], 'th') . "<tbody>\n" : $pre_tr($match[2])) . $pre_tr($match[4]) . "\n</table>";
			},
			preg_replace(
				'~(\n(    -|mysql)&gt; )(.+)~',
				"\\1<code class='jush-sql'>\\3</code>",
				preg_replace('~(.+)\n---+\n~', "<b>\\1</b>\n", h($comment))
			)
		) . "</pre>\n";
	}

	/** Get input for editing a comment
	* @param 'SCHEMA'|'TABLE'|'COLUMN' $type
	* @param string $attrs attributes to use inside the tag
	* @param ?string $comment null if the driver doesn't return comments
	* @return string HTML code
	*/
	function commentInput(string $type, string $attrs, ?string $comment): string {
		$value = h($comment);
		return (preg_match('~\n~', $value) // $value is never null unlike $comment
			? "<textarea$attrs rows='2' cols='" . ($type == 'TABLE' ? 20 : 30) . "' style='vertical-align: bottom;'>\n$value</textarea>" // \n to preserve the leading newline
			: "<input$attrs value='$value'>"
		);
	}

	/** Print links after select heading
	* @param TableStatus $tableStatus
	* @param ?string $set new item options, NULL for no new item
	*/
	function selectLinks(array $tableStatus, ?string $set = ""): void {
		$name = $tableStatus["Name"];
		echo '<p class="links">';
		$links = array();
		if ($name != "") {
			$links["select"] = lang(57);
		}
		if (support("table") || support("indexes")) {
			$links["table"] = lang(58);
		}
		if (support("table")) {
			if (is_view($tableStatus)) {
				if (support("view")) {
					$links["view"] = lang(59);
				}
			} elseif (function_exists('Adminer\alter_table') && $name != "") {
				$links["create"] = lang(60);
			}
		}
		if ($set !== null) {
			$links["edit"] = lang(61);
		}
		foreach ($links as $key => $val) {
			echo " <a href='" . h(ME) . "$key=" . url_escape($name) . ($key == "edit" ? $set : "") . "'" . bold(isset($_GET[$key])) . ">$val</a>";
		}
		echo "\n";
	}

	/** Get foreign keys for table
	* @return ForeignKey[] same format as foreign_keys()
	*/
	function foreignKeys(string $table): array {
		return foreign_keys($table);
	}

	/** Find backward keys for table
	* @return BackwardKey[]
	*/
	function backwardKeys(string $table, string $tableName): array {
		return array();
	}

	/** Print backward keys for row
	* @param BackwardKey[] $backwardKeys
	* @param string[] $row
	*/
	function backwardKeysPrint(array $backwardKeys, array $row): void {
	}

	/** Query printed in select before execution
	* @param string $query query to be executed
	* @param float $start start time of the query
	*/
	function selectQuery(string $query, float $start, bool $failed = false): string {
		$return = "\n";
		if (!$failed && ($warnings = driver()->warnings())) {
			$id = "warnings";
			$return = ", <a href='#$id' class='toggle'>" . lang(62) . "</a>"
				. "$return<div id='$id' class='hidden'>\n$warnings</div>\n"
			;
		}
		return "<p><code class='sql jush-" . JUSH . "'>" . h(str_replace("\n", " ", $query)) . "</code> <span class='time'>(" . format_time($start) . ")</span>"
			. (support("sql") ? " <a href='" . h(ME) . "sql=" . url_escape($query) . "' class='hover'>" . lang(20) . "</a>" : "")
			. $return
		;
	}

	/** Query printed in SQL command before execution
	* @param string $query query to be executed
	* @return string escaped query to be printed
	*/
	function sqlCommandQuery(string $query): string {
		return shorten_utf8(trim($query), 1000);
	}

	/** Print HTML code just before the Execute button in SQL command */
	function sqlPrintAfter(): void {
	}

	/** Get the maximum length of a URL with the query from SQL command, 0 to never put the query to the URL */
	function sqlUrlLength(): int {
		return 2000; // reasonable minimum is 2048
	}

	/** Get EXPLAIN of a SELECT in SQL command
	* @param string[] $orgtables table => orgtable from the result of $query
	* @return string HTML
	*/
	function explain(Db $connection, string $query, array $orgtables): string {
		$result = explain($connection, $query);
		if (!$result) {
			return "";
		}
		ob_start();
		print_select_result($result, $connection, $orgtables);
		return ob_get_clean();
	}

	/** Description of a row in a table
	* @return string SQL expression, empty string for no description
	*/
	function rowDescription(string $table): string {
		return "";
	}

	/** Get descriptions of selected data
	* @param list<array<?string>> $rows all data to print
	* @param list<ForeignKey>[] $foreignKeys
	* @return list<array<?string>>
	*/
	function rowDescriptions(array $rows, array $foreignKeys): array {
		return $rows;
	}

	/** Get a link to use in select table
	* @param string $val raw value of the field
	* @param array{type: string} $field
	* @return string|void null to create the default link
	*/
	function selectLink(?string $val, array $field) {
	}

	/** Value printed in select table
	* @param ?string $val HTML-escaped value to print
	* @param ?string $link link to foreign key
	* @param array{type: string, full_type?: string} $field
	* @param string $original original value before applying editVal() and escaping
	*/
	function selectVal(?string $val, ?string $link, array $field, ?string $original): string {
		$return = ($val === null ? "<i>NULL</i>"
			: (preg_match("~char|binary|boolean~", $field["type"]) && !preg_match("~var~", $field["type"]) ? "<code>$val</code>"
			: (preg_match('~^jsonb?$~', $field["full_type"]) ? "<code class='jush-json'>$val</code>"
			: $val)
		));
		if (is_blob($field) && !is_utf8($val)) {
			$return = "<i>" . lang(63, strlen($original)) . "</i>";
		}
		return ($link ? "<a href='" . h($link) . "'" . (is_url($link) ? target_blank() : "") . ">$return</a>" : $return);
	}

	/** Value conversion used in select and edit
	* @param array{type: string} $field
	*/
	function editVal(?string $val, array $field): ?string {
		return $val;
	}

	/** Get configuration options for AdminerConfig
	* @return string[] key is config description, value is HTML
	*/
	function config(): array {
		return array();
	}

	/** Print table structure in tabular format
	* @param Field[] $fields
	* @param TableStatus $tableStatus
	*/
	function tableStructurePrint(array $fields, ?array $tableStatus = null): void {
		echo "<div class='scrollable'>\n";
		echo "<table class='nowrap odds'>\n";
		echo "<thead><tr><th>" . lang(64) . "<th>" . lang(65) . (support("comment") ? "<th>" . lang(66) : "") . "<tbody>\n";
		$user_types = (support("type") ? types() : array()); // not structuredTypes() - the types created by extensions are offered in the type dropdown but the type page doesn't manage them
		foreach ($fields as $field) {
			echo "<tr><th>" . h($field["field"]) . doc_link(array(JUSH => $field["doc"]));
			$type = h($field["full_type"]);
			$collation = h($field["collation"]);
			echo "<td><span title='$collation'>"
				. (in_array($type, $user_types)
					? "<a href='" . h(ME . 'type=' . url_escape($type)) . "'>$type</a>"
					: $type . ($collation && isset($tableStatus["Collation"]) && $collation != $tableStatus["Collation"] ? " $collation" : ""))
				. "</span>"
			;
			echo ($field["null"] ? " <i>NULL</i>" : "");
			echo ($field["auto_increment"] ? " <i>" . lang(67) . "</i>" : "");
			echo (isset($field["default"])
				? " <span title='" . lang(68) . "'>[<b>" . ($field["generated"] || $field["default_sql"]
					? "<code class='sql jush-" . JUSH . "'>" . shorten_utf8(preg_replace('~\s+~', ' ', ltrim($field["default"])), 80, "</code>")
					: h($field["default"])
				) . "</b>]</span>"
				: ""
			);
			echo (support("comment") ? "<td>" . adminer()->commentValue('COLUMN', $field["comment"]) : "");
			echo "\n";
		}
		echo "</table>\n";
		echo "</div>\n";
	}

	/** Print list of indexes on table in tabular format
	* @param Index[] $indexes
	* @param TableStatus $tableStatus
	*/
	function tableIndexesPrint(array $indexes, array $tableStatus): void {
		$partial = false;
		foreach ($indexes as $name => $index) {
			$partial |= !!$index["partial"];
		}
		echo "<table>\n";
		$default_algorithm = first(driver()->indexAlgorithms($tableStatus));
		foreach ($indexes as $name => $index) {
			ksort($index["columns"]); // enforce correct columns order
			$print = array();
			foreach ($index["columns"] as $key => $val) {
				$print[] = "<i>" . h($val) . "</i>"
					. ($index["lengths"][$key] ? "(" . h($index["lengths"][$key]) . ")" : "")
					. ($index["descs"][$key] ? " DESC" : "")
				;
			}

			echo "<tr title='" . h($name) . "'>";
			echo "<th>" . h($index["type"]) . ($default_algorithm && $index['algorithm'] != $default_algorithm ? " (" . h($index['algorithm']) . ")" : "");
			echo "<td>" . implode(", ", $print) . ($index["invalid"] ? " <span class='error'>INVALID</span>" : "");
			if ($partial) {
				echo "<td>" . ($index['partial'] ? "<code class='sql jush-" . JUSH . "'>WHERE " . h($index['partial']) : "");
			}
			echo "\n";
		}
		echo "</table>\n";
	}

	/** Get the pattern for the name of a new object, empty string lets the database choose it
	* @param 'PRIMARY'|'UNIQUE'|'INDEX'|'FULLTEXT'|'SPATIAL'|'VECTOR'|'FOREIGN'|'CHECK'|'TRIGGER' $type
	* @return string {table}, {columns} joined by _ (UPDATE OF prefixed by _ in TRIGGER, none in CHECK), {timing} and {event} as first letters (e.g. biu) and {type} as row or statement in TRIGGER
	*/
	function namePattern(string $type): string {
		if ($type == "FOREIGN" || $type == "CHECK") {
			return "";
		}
		if ($type == "TRIGGER") {
			return "{table}_{timing}{event}";
		}
		return (JUSH == "sql" ? "" : "{table}_") . "{columns}";
	}

	/** Get HTML for choosing a column in the Select, Search and Sort boxes of select
	* @param string[] $columns selectable columns
	*/
	function selectColumnInput(string $attrs, array $columns, ?string $value = "", string $placeholder = ""): string {
		return select_input($attrs, $columns, $value, $placeholder);
	}

	/** Print columns box in select
	* @param list<string> $select result of selectColumnsProcess()[0]
	* @param string[] $columns selectable columns
	*/
	function selectColumnsPrint(array $select, array $columns): void {
		print_fieldset("select", lang(69), $select);
		$i = 0;
		$select[""] = array();
		foreach ($select as $key => $val) {
			$val = idx($_GET["columns"], $key, array());
			$column = adminer()->selectColumnInput(
				" name='columns[$i][col]' aria-labelledby='legend-select' data-default=''" . on('change', ($key !== "" ? 'selectFieldChange' : 'selectAddRow')),
				$columns,
				$val["col"]
			);
			echo "<div>" . (driver()->functions || driver()->grouping
				? html_select(
					"columns[$i][fun]",
					array(-1 => "") + array_filter(array(lang(70) => driver()->functions, lang(71) => driver()->grouping)),
					$val["fun"],
					" data-default=''" . on('change', ($key !== "" ? 'helpClose' : 'selectFunAddRow'))
						. on_help_value(' (.*)|$', '($1)'),
					'legend-select'
				) . "($column)"
				: $column
			) . "</div>\n";
			$i++;
		}
		echo "</div></fieldset>\n";
	}

	/** Print search box in select
	* @param list<string> $where result of selectSearchProcess()
	* @param string[] $columns selectable columns
	* @param Index[] $indexes
	* @param ?TableStatus $tableStatus
	*/
	function selectSearchPrint(array $where, array $columns, array $indexes, ?array $tableStatus = null): void {
		print_fieldset("search", lang(18), $where);
		foreach ($indexes as $i => $index) {
			if ($index["type"] == "FULLTEXT") {
				echo "<div>(<i>" . implode("</i>, <i>", array_map('Adminer\h', $index["columns"])) . "</i>) " . h(driver()->fulltextOperator);
				echo " <input type='search' name='fulltext[" . h($i) . "]' aria-labelledby='legend-search'"
					. " value='" . h(idx($_GET["fulltext"], $i)) . "' data-default=''" . on('input', 'selectFieldChange') . ">";
				echo (JUSH == 'sql' ? checkbox("boolean[$i]", 1, isset($_GET["boolean"][$i]), "BOOL") : '');
				echo "</div>\n";
			}
		}
		$operators = adminer()->operators($tableStatus);
		foreach (array_merge((array) $_GET["where"], array(array())) as $i => $val) {
			$i = number($i); // the key from the URL can contain anything, selectAddRow() creates keys like 01
			if (!$val || (("$val[col]$val[val]" != "" || preg_match('~NULL$~', $val["op"])) && in_array($val["op"], $operators))) {
				echo "<div>" . adminer()->selectColumnInput(
					" name='where[$i][col]' aria-labelledby='legend-search' data-default=''" . on('change', ($val ? 'selectFieldChange' : 'selectAddRow')),
					$columns,
					$val["col"],
					"(" . lang(72) . ")"
				);
				// the first operator is selected by the browser if none is
				echo html_select("where[$i][op]", $operators, $val["op"], " data-default='" . h(first($operators)) . "'" . on('change', 'selectFirstChange'), 'legend-search');
				echo "<input type='search' name='where[$i][val]' aria-labelledby='legend-search' value='" . h($val["val"]) . "' data-default=''"
					. on('input', 'selectFirstChange') . on('keydown', 'selectSearchKeydown') . on('search', 'selectSearchSearch') . ">";
				echo "</div>\n";
			}
		}
		echo "</div></fieldset>\n";
	}

	/** Print order box in select
	* @param list<string> $order result of selectOrderProcess()
	* @param string[] $columns selectable columns
	* @param Index[] $indexes
	*/
	function selectOrderPrint(array $order, array $columns, array $indexes): void {
		print_fieldset("sort", lang(73), $order);
		$i = 0;
		foreach ((array) $_GET["order"] as $key => $val) {
			if ($val != "") {
				echo "<div>" . adminer()->selectColumnInput(" name='order[$i]' aria-labelledby='legend-sort' data-default=''" . on('change', 'selectFieldChange'), $columns, $val);
				echo checkbox("desc[$i]", 1, isset($_GET["desc"][$key]), lang(74)) . "</div>\n";
				$i++;
			}
		}
		echo "<div>" . adminer()->selectColumnInput(" name='order[$i]' aria-labelledby='legend-sort' data-default=''" . on('change', 'selectAddRow'), $columns);
		echo checkbox("desc[$i]", 1, false, lang(74)) . "</div>\n";
		echo "</div></fieldset>\n";
	}

	/** Print limit box in select */
	function selectLimitPrint(int $limit): void {
		echo "<fieldset><legend id='legend-limit'>" . lang(75) . "</legend><div>"; // <div> for easy styling
		// data-default - the same value as in selectLimitProcess()
		// 0 is printed as an empty value, both mean no limit
		echo "<input type='number' name='limit' class='size' aria-labelledby='legend-limit' value='" . h($limit ?: "") . "' data-default='50'" . on('input', 'selectFieldChange') . ">";
		echo "</div></fieldset>\n";
	}

	/** Print text length box in select
	* @param numeric-string $text_length result of selectLengthProcess()
	*/
	function selectLengthPrint(string $text_length): void {
		echo "<fieldset><legend id='legend-length'>" . lang(76) . "</legend><div>";
		// data-default - the same value as in selectLengthProcess()
		echo "<input type='number' name='text_length' class='size' aria-labelledby='legend-length' value='" . h($text_length) . "' data-default='100'>";
		echo "</div></fieldset>\n";
	}

	/** Print action box in select
	* @param Index[] $indexes
	*/
	function selectActionPrint(array $indexes): void {
		echo "<fieldset><legend>" . lang(77) . "</legend><div>";
		echo "<input type='submit' value='" . lang(69) . "'>";
		echo " <span id='noindex' title='" . lang(78) . "'></span>";
		echo "<script" . nonce() . ">\n";
		echo "const indexColumns = ";
		$columns = array();
		foreach ($indexes as $index) {
			$current_key = reset($index["columns"]);
			if ($index["type"] != "FULLTEXT" && $current_key) {
				$columns[$current_key] = 1;
			}
		}
		$columns[""] = 1;
		foreach ($columns as $key => $val) {
			json_row($key);
		}
		echo ";\n";
		echo "selectFieldChange.call(qs('#form')['select']);\n";
		echo "</script>\n";
		echo "</div></fieldset>\n";
	}

	/** Print command box in select
	* @return bool whether to print default commands
	*/
	function selectCommandPrint(): bool {
		return !information_schema(DB);
	}

	/** Print import box in select
	* @return bool whether to print default import
	*/
	function selectImportPrint(): bool {
		return !information_schema(DB);
	}

	/** Print extra text in the end of a select form
	* @param string[] $emailFields fields holding e-mails
	* @param string[] $columns selectable columns
	*/
	function selectEmailPrint(array $emailFields, array $columns): void {
	}

	/** Process columns box in select
	* @param string[] $columns selectable columns
	* @param Index[] $indexes
	* @return list<list<string>> [[select_expressions], [group_expressions]]
	*/
	function selectColumnsProcess(array $columns, array $indexes): array {
		$select = array(); // select expressions, empty for *
		$group = array(); // expressions without aggregation - will be used for GROUP BY if an aggregation function is used
		foreach ((array) $_GET["columns"] as $key => $val) {
			if ($val["fun"] == "count" || ($val["col"] != "" && (!$val["fun"] || in_array($val["fun"], driver()->functions) || in_array($val["fun"], driver()->grouping)))) {
				$select[$key] = apply_sql_function($val["fun"], ($val["col"] != "" ? idf_escape($val["col"]) : "*"));
				if (!in_array($val["fun"], driver()->grouping)) {
					$group[] = $select[$key];
				}
			}
		}
		return array($select, $group);
	}

	/** Process search box in select
	* @param Field[] $fields
	* @param Index[] $indexes
	* @param ?TableStatus $tableStatus
	* @return list<string> expressions to join by AND
	*/
	function selectSearchProcess(array $fields, array $indexes, ?array $tableStatus = null): array {
		$return = array();
		foreach ($indexes as $i => $index) {
			if ($index["type"] == "FULLTEXT" && idx($_GET["fulltext"], $i) != "") {
				$return[] = driver()->fulltextSql($i, $index, $_GET["fulltext"][$i], isset($_GET["boolean"][$i]));
			}
		}
		$operators = adminer()->operators($tableStatus);
		foreach ((array) $_GET["where"] as $key => $val) {
			// the form doesn't send the fields holding the default value, the first operator is preselected by the browser
			$val += array("col" => "", "op" => first($operators), "val" => "");
			$_GET["where"][$key] = $val; // used also by selectSearchPrint() and by the COUNT(*) links
			$col = $val["col"];
			if (("$col$val[val]" != "" || preg_match('~NULL$~', $val["op"])) && in_array($val["op"], $operators)) {
				if ($val["op"] == "SQL" && (!$_POST || !verify_token())) {
					SqlDb::$untrusted = true; // the condition can be sent by GET which is not protected by the CSRF token
				}
				$conds = array();
				foreach (($col != "" ? array($col => idx($fields, $col, array())) : $fields) as $name => $field) {
					if ($col != "" || is_searchable($field, $val)) { // search anywhere
						$conds[] = adminer()->selectSearchCondition(driver()->convertSearch(idf_escape($name), $val, $field), $val["op"], $val["val"]);
					}
				}
				$return[] =
					(count($conds) == 1 ? $conds[0] :
					($conds ? "(" . implode(" OR ", $conds) . ")" :
					"1 = 0"
				));
			}
		}
		return $return;
	}

	/** Create SQL condition from one row of the search box in select
	* @param string $column SQL expression, e.g. the escaped column passed through Driver::convertSearch()
	* @param string $op one of operators()
	*/
	function selectSearchCondition(string $column, string $op, string $val): string {
		if (preg_match('~IN$~', $op)) {
			return "$column $op " . ($val != "" ? process_in($val) : "(NULL)");
		}
		if ($op == "BETWEEN") {
			return "$column $op " . process_between($val);
		}
		if ($op == "SQL") {
			return "$column $val"; // SQL injection
		}
		if (preg_match('~^(I?LIKE) %%$~', $op, $match)) {
			// the searched value is compared with the value displayed in select, so it is not passed through unconvert_field()
			return "$column $match[1] " . q("%$val%");
		}
		if ($op == "FIND_IN_SET") {
			return "$op(" . q($val) . ", $column)";
		}
		return "$column $op" . (!preg_match('~NULL$~', $op) ? " " . q($val) : "");
	}

	/** Process order box in select
	* @param Field[] $fields
	* @param Index[] $indexes
	* @return list<string> expressions to join by comma
	*/
	function selectOrderProcess(array $fields, array $indexes): array {
		$return = array();
		foreach ((array) $_GET["order"] as $key => $val) {
			if ($val != "") {
				// a backslash escapes the closing quote in ClickHouse
				// only the functions offered by Adminer, the link can come from another site
				$function = preg_match('~^((COUNT\(DISTINCT |([A-Z0-9_]+)\()(`(?:[^`\\\\]|``)+`|"(?:[^"\\\\]|"")+")\)|COUNT\(\*\))$~', $val, $match)
					&& ($match[3] == "" || in_array(strtolower($match[3]), array_merge(driver()->functions, driver()->grouping)))
				;
				$return[] = ($function ? $val : idf_escape($val))
					. (isset($_GET["desc"][$key]) ? " DESC" . (JUSH == 'pgsql' && (!isset($fields[$val]) || $fields[$val]["null"]) ? " NULLS LAST" : "") : "")
				;
			}
		}
		return $return;
	}

	/** Process limit box in select */
	function selectLimitProcess(): int {
		return (isset($_GET["limit"]) ? intval($_GET["limit"]) : 50);
	}

	/** Process length box in select
	* @return numeric-string number of characters to shorten texts, will be escaped, empty string means unlimited
	*/
	function selectLengthProcess(): string {
		return (isset($_GET["text_length"]) ? "$_GET[text_length]" : "100");
	}

	/** Process extras in select form
	* @param string[] $where AND conditions
	* @param list<ForeignKey>[] $foreignKeys
	* @return bool true if processed, false to process other parts of form
	*/
	function selectEmailProcess(array $where, array $foreignKeys): bool {
		return false;
	}

	/** Build SQL query used in select
	* @param list<string> $select result of selectColumnsProcess()[0]
	* @param list<string> $where result of selectSearchProcess()
	* @param list<string> $group result of selectColumnsProcess()[1]
	* @param list<string> $order result of selectOrderProcess()
	* @param int $limit result of selectLimitProcess()
	* @param int $page index of page starting at zero
	* @return string empty string to use default query
	*/
	function selectQueryBuild(array $select, array $where, array $group, array $order, int $limit, ?int $page): string {
		return "";
	}

	/** Send a request to the database server, called for every query including the internal ones
	* @param callable(): mixed $callback sends the request and returns its result
	* @return mixed the result of $callback
	*/
	function executeQuery(string $query, callable $callback) {
		// $query also describes the requests of non-SQL drivers and API calls like beginning a transaction
		return $callback();
	}

	/** Query printed after execution in the message
	* @param string $query executed query
	* @param string $time elapsed time
	*/
	function messageQuery(string $query, string $time, bool $failed = false): string {
		restart_session();
		$history = &get_session("queries");
		if (!idx($history, $_GET["db"])) {
			$history[$_GET["db"]] = array();
		}
		if (strlen($query) > 1e6) {
			$query = preg_replace('~[\x80-\xFF]+$~', '', substr($query, 0, 1e6)) . "\n…"; // [\x80-\xFF] - valid UTF-8, \n - can end by one-line comment
		}
		$history[$_GET["db"]][] = array($query, time(), $time); // not DB - $_GET["db"] is changed in database.inc.php //! respect $_GET["ns"]
		$sql_id = "sql-" . count($history[$_GET["db"]]);
		$return = "<a href='#$sql_id' class='toggle'>" . lang(79) . "</a> " . copy_icon() . "\n";
		if (!$failed && ($warnings = driver()->warnings())) {
			$id = "warnings-" . count($history[$_GET["db"]]);
			$return = "<a href='#$id' class='toggle'>" . lang(62) . "</a>, $return<div id='$id' class='hidden'>\n$warnings</div>\n";
		}
		return " <span class='time'>" . @date("H:i:s") . "</span>" // @ - time zone may be not set
			. " $return<div id='$sql_id' class='hidden'><pre><code class='jush-" . JUSH . "'"
			. (utf8_length($query) > 1e4 ? " data-full='" . h($query) . "'" : "")
			. ">" . shorten_utf8($query, 1e4) . "</code></pre>"
			. ($time ? " <span class='time'>($time)</span>" : '')
			. (support("sql")
				? '<p><a href="' . h(str_replace("db=" . url_escape(DB), "db=" . url_escape($_GET["db"]), ME) . 'sql=&history=' . (count($history[$_GET["db"]]) - 1)) . '">' . lang(20) . '</a>'
				: '')
			. '</div>'
		;
	}

	/** Get HTML of the last error message; the raw message is in connection()->error */
	function error(): string {
		return error(); // the function defined by the driver, not this method
	}

	/** Print before edit form
	* @param Field[] $fields
	* @param mixed $row
	* @param string $query query which got the row
	* @param string $time output of format_time()
	*/
	function editRowPrint(string $table, array $fields, $row, ?bool $update, string $query = '', string $time = ''): void {
		// some drivers get the row without a query; the query selects a single row so there's no point in editing it
		echo ($query != ""
			? "<p><code class='sql jush-" . JUSH . "'>" . h(str_replace("\n", " ", $query)) . "</code> <span class='time'>($time)</span>\n"
			: ""
		);
	}

	/** Functions displayed in edit form
	* @param Field|array{null:bool} $field
	* @return string[]
	*/
	function editFunctions(array $field): array {
		$return = ($field["null"] ? "NULL/" : "");
		$has_value = isset($_GET["select"]) || where($_GET); // the field displays a value to modify, which is also the case in Clone
		foreach (array(driver()->insertFunctions, driver()->editFunctions) as $key => $functions) {
			if (!$key || (!isset($_GET["call"]) && $has_value)) { // relative functions
				foreach ($functions as $pattern => $val) {
					if (!$pattern || preg_match("~$pattern~", $field["type"])) {
						$return .= "/$val";
					}
				}
			}
			if ($key && $functions && !preg_match('~set|bool~', $field["type"]) && !is_blob($field)) {
				$return .= "/SQL";
			}
		}
		if ($field["auto_increment"] && !$has_value) {
			$return = lang(67);
		}
		return explode("/", $return);
	}

	/** Get options to display edit field
	* @param ?string $table null in call.inc.php
	* @param Field $field
	* @param string $attrs attributes to use inside the tag
	* @param string|string[]|false|null $value false means original value
	* @return string custom input field or empty string for default
	*/
	function editInput(?string $table, array $field, string $attrs, $value): string {
		if ($field["type"] == "enum") {
			return (isset($_GET["select"]) ? "<label><input type='radio'$attrs value='orig' checked><i>" . lang(12) . "</i></label> " : "")
				. enum_input("radio", $attrs, $field, $value, "NULL")
			;
		}
		return "";
	}

	/** Get hint for edit field
	* @param ?string $table null in call.inc.php
	* @param Field $field
	*/
	function editHint(?string $table, array $field, ?string $value): string {
		return "";
	}

	/** Process sent input
	* @param Field $field
	* @return string expression to use in a query
	*/
	function processInput(array $field, string $value, ?string $function = ""): string {
		if ($function == "SQL") {
			return $value; // SQL injection
		}
		$name = $field["field"];
		$return = q($value);
		if (preg_match('~^(now|getdate|uuid)$~', $function)) {
			$return = "$function()";
		} elseif (preg_match('~^current_(date|timestamp)$~', $function)) {
			$return = $function;
		} elseif (preg_match('~^([+-]|\|\|)$~', $function)) {
			$return = idf_escape($name) . " $function $return";
		} elseif (preg_match('~^[+-] interval$~', $function)) {
			$return = idf_escape($name) . " $function " . (preg_match("~^(\\d+|'[0-9.: -]') [A-Z_]+\$~i", $value) && JUSH != "pgsql" ? $value : $return);
		} elseif (preg_match('~^(addtime|subtime|concat)$~', $function)) {
			$return = "$function(" . idf_escape($name) . ", $return)";
		} elseif (preg_match('~^(md5|sha1|password|encrypt)$~', $function)) {
			$return = "$function($return)";
		}
		return unconvert_field($field, $return);
	}

	/** Return export output options
	* @return string[]
	*/
	function dumpOutput(): array {
		$return = array('text' => lang(80), 'file' => lang(81));
		if (function_exists('gzencode')) {
			$return['gz'] = 'gzip';
		}
		return $return;
	}

	/** Return export format options
	* @return string[] empty to disable export
	*/
	function dumpFormat(): array {
		return (support("dump") ? array('sql' => 'SQL') : array()) + array('csv' => 'CSV,', 'csv;' => 'CSV;', 'tsv' => 'TSV');
	}

	/** Print HTML code in the export form
	* @return void prints data
	*/
	function dumpPrint(): void {
	}

	/** Export database structure
	* @return void prints data
	*/
	function dumpDatabase(string $db): void {
	}

	/** Export table structure
	* @param int $is_view 0 table, 1 view, 2 temporary view table
	* @return void prints data
	*/
	function dumpTable(string $table, string $style, int $is_view = 0): void {
		if ($_POST["format"] != "sql") {
			echo "\xef\xbb\xbf"; // UTF-8 byte order mark
			if ($style) {
				dump_csv(array_keys(fields($table)));
			}
		} else {
			if ($is_view == 2) {
				$fields = array();
				foreach (fields($table) as $name => $field) {
					$fields[] = idf_escape($name) . " " . full_type_sql($field);
				}
				$create = "CREATE TABLE " . table($table) . " (" . implode(", ", $fields) . ")";
			} else {
				$create = create_sql($table, $_POST["auto_increment"], $style);
			}
			set_utf8mb4($create);
			if ($style && $create) {
				if (($style == "DROP+CREATE" && !function_exists('Adminer\drop_sql')) || $is_view == 1) { // drop_sql() drops all tables at the beginning of the export
					echo "DROP " . ($is_view == 2 ? "VIEW" : "TABLE") . " IF EXISTS " . table($table) . ";\n";
				}
				if ($is_view == 1) {
					$create = remove_definer($create);
				}
				echo "$create;\n\n";
			}
		}
	}

	/** Export table data
	* @param string $query empty to select the rows by Driver::select() from the parts below
	* @param list<string> $select
	* @param list<string> $where
	* @param list<string> $group
	* @param list<string> $order
	* @return void prints data
	*/
	function dumpData(string $table, string $style, string $query, array $select = array(), array $where = array(), array $group = array(), array $order = array()): void {
		if ($style) {
			$max_packet = (JUSH == "sqlite" ? 0 : 1048576); // default, minimum is 1024
			$fields = array();
			$identity_insert = false;
			if ($_POST["format"] == "sql") {
				// truncating right before the inserts keeps the other tables filled if the import fails
				if ($style == "TRUNCATE+INSERT" && !function_exists('Adminer\truncate_all_sql')) {
					echo truncate_sql($table) . ";\n";
				}
				$fields = fields($table);
				if (JUSH == "mssql") {
					foreach ($fields as $field) {
						if ($field["auto_increment"]) {
							echo "SET IDENTITY_INSERT " . table($table) . " ON;\n";
							$identity_insert = true;
							break;
						}
					}
				}
			}
			// the query is used by the SQL command page, which exports a result belonging to no table, and by the UNION in select
			$result = ($query != ""
				? connection()->query($query, 1) // 1 - MYSQLI_USE_RESULT
				: driver()->select($table, ($select ?: array("*")), $where, $group, $order, 0) // 0 - all rows
			);
			if ($result) {
				$insert = "";
				$buffer = "";
				$keys = array();
				$generated = array();
				$overriding = "";
				$suffix = "";
				$fetch_function = ($table != '' ? 'fetch_assoc' : 'fetch_row');
				$count = 0;
				while ($row = $result->$fetch_function()) {
					if (!$keys) {
						$values = array();
						foreach ($row as $val) {
							$field = $result->fetch_field();
							// MS SQL rowversion can't be inserted; MySQL privileges are the user's, so they don't mark such a column
							if (idx($fields[$field->name], 'generated') || (JUSH == "mssql" && isset($fields[$field->name]) && !isset($fields[$field->name]["privileges"]["insert"]))) {
								$generated[$field->name] = true;
								continue;
							}
							$keys[] = $field->name;
							if (JUSH == "pgsql" && isset($fields[$field->name]) && is_identity_always($fields[$field->name])) {
								$overriding = " OVERRIDING SYSTEM VALUE";
							}
							$key = idf_escape($field->name);
							$values[] = "$key = VALUES($key)";
						}
						$suffix = ($style == "INSERT+UPDATE" ? "\nON DUPLICATE KEY UPDATE " . implode(", ", $values) : "") . ";\n";
					}
					foreach ($row as $key => $val) {
						if (is_array($val)) { // nested values of the document drivers, printed as tables by select_value()
							$row[$key] = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
						}
					}
					if ($_POST["format"] != "sql") {
						if ($style == "table") {
							dump_csv($keys);
							$style = "INSERT";
						}
						dump_csv($row);
					} else {
						if (!$insert) {
							$insert = "INSERT INTO " . table($table) . " (" . implode(", ", array_map('Adminer\idf_escape', $keys)) . ")$overriding VALUES";
						}
						foreach ($row as $key => $val) {
							if ($generated[$key]) {
								unset($row[$key]);
								continue;
							}
							$field = $fields[$key];
							$row[$key] = ($val === null ? "NULL"
								: ($val === false ? 0
								: unconvert_field($field, preg_match(number_type(), $field["type"]) && !preg_match('~\[~', $field["full_type"]) && is_numeric($val)
									? $val
									: (!is_blob($field) || is_utf8($val) ? q($val) : driver()->quoteBinary($val)))
							));
						}
						$s = ($max_packet ? "\n" : " ") . "(" . implode(",\t", $row) . ")";
						if (!$buffer) {
							$buffer = $insert . $s;
						} elseif (
							JUSH == 'mssql'
							? $count % 1000 != 0 // https://learn.microsoft.com/en-us/sql/t-sql/queries/table-value-constructor-transact-sql#limitations-and-restrictions
							: strlen($buffer) + 4 + strlen($s) + strlen($suffix) < $max_packet // 4 - length specification
						) {
							$buffer .= ",$s";
						} else {
							echo $buffer . $suffix;
							$buffer = $insert . $s;
						}
					}
					$count++;
				}
				if ($buffer) {
					echo $buffer . $suffix;
				}
			} elseif ($_POST["format"] == "sql") {
				echo "-- " . str_replace("\n", " ", connection()->error) . "\n";
			} else {
				dump_csv(array(connection()->error));
			}
			if ($identity_insert) {
				echo "SET IDENTITY_INSERT " . table($table) . " OFF;\n";
			}
		}
	}

	/** Set export filename
	* @return string filename without extension
	*/
	function dumpFilename(string $identifier): string {
		return friendly_url($identifier != "" ? $identifier : (SERVER ?: "localhost"));
	}

	/** Send headers for export
	* @return string extension
	*/
	function dumpHeaders(string $identifier, bool $multi_table = false): string {
		$output = $_POST["output"];
		$ext = (preg_match('~sql~', $_POST["format"]) ? "sql" : ($multi_table ? "tar" : "csv")); // multiple CSV packed to TAR
		header("Content-Type: " .
			($output == "gz" ? "application/x-gzip" :
			($ext == "tar" ? "application/x-tar" :
			($ext == "sql" || $output != "file" ? "text/plain" : "text/csv") . "; charset=utf-8"
		)));
		if ($output == "gz") {
			ob_start(function ($string) {
				// ob_start() callback receives an optional parameter $phase but gzencode() accepts optional parameter $level
				return gzencode($string);
			}, 1e6);
		}
		return $ext;
	}

	/** Print text after export
	* @return void prints data
	*/
	function dumpFooter(): void {
		if ($_POST["format"] == "sql") {
			echo "-- " . gmdate("Y-m-d H:i:s e") . "\n";
		}
	}

	/** Set the path of the file for webserver load
	* @return string path of the sql dump file
	*/
	function importServerPath(): string {
		return "adminer.sql";
	}

	/** Print fieldsets with other import formats
	* @return void prints data
	*/
	function importPrint(): void {
	}

	/** Import data sent to the import form and print the result
	* @return bool whether the data was imported, false to import them as SQL commands
	*/
	function importProcess(): bool {
		return false;
	}

	/** Print homepage
	* @return bool whether to print default homepage
	*/
	function homepage(): bool {
		echo '<p class="links">' . ($_GET["ns"] == "" && support("database") ? '<a href="' . h(ME) . 'database=">' . lang(82) . "</a>\n" : "");
		echo (support("scheme") ? "<a href='" . h(ME) . "scheme='>" . ($_GET["ns"] != "" ? lang(83) : lang(84)) . "</a>\n" : "");
		echo ($_GET["ns"] !== "" ? '<a href="' . h(ME) . 'schema=">' . lang(85) . "</a>\n" : "");
		echo (support("privileges") ? "<a href='" . h(ME) . "privileges='>" . lang(86) . "</a>\n" : "");
		if ($_GET["ns"] !== "") {
			echo (support("routine") ? "<a href='#routines'>" . lang(87) . "</a>\n" : "");
			echo (support("sequence") ? "<a href='#sequences'>" . lang(88) . "</a>\n" : "");
			echo (support("type") ? "<a href='#user-types'>" . lang(0) . "</a>\n" : "");
			echo (support("event") ? "<a href='#events'>" . lang(89) . "</a>\n" : "");
		}
		return true;
	}

	/** Change columns of the tables overview
	* @param array{string, 1?: string, 2?: string}[] $columns [$key => [$title, $link, $link_title]], $title and $link_title are HTML, $link is a URL parameter, $key "Name" is the table name
	* @return array{string, 1?: string, 2?: string}[]
	*/
	function tablesColumns(array $columns): array {
		return $columns;
	}

	/** Print navigation after Adminer title
	* @param string $missing can be "auth" if there is no database connection, "db" if there is no database selected, "ns" with invalid schema
	*/
	function navigation(string $missing): void {
		echo "<h1>" . adminer()->name() . " <span class='version'>" . VERSION;
		$new_version = $_COOKIE["adminer_version"];
		$version = (version_compare(VERSION, $new_version) < 0 ? h($new_version) : "") . version_iframe();
		echo " <a href='https://www.adminer.org/#download'" . target_blank() . " id='version'" . ($version ? "" : " hidden") . ">$version</a>";
		echo "</span></h1>\n";
		// this is matched by compile.php
		switch_lang();
		if ($missing == "auth") {
			$output = "";
			foreach ((array) $_SESSION["pwds"] as $vendor => $servers) {
				foreach ($servers as $server => $usernames) {
					$name = h(get_setting("vendor-$vendor-$server") ?: get_driver($vendor));
					foreach ($usernames as $username => $password) {
						if ($name && $password !== null) {
							$dbs = $_SESSION["db"][$vendor][$server][$username];
							foreach (($dbs ? array_keys($dbs) : array("")) as $db) {
								$output .= "<li><a href='" . h(auth_url($vendor, $server, $username, $db)) . "'>($name) "
									. h("$username@")
									. ($server != "" ? adminer()->serverName($server) : "")
									. h($db != "" ? " - $db" : "")
									. "</a>\n"
								;
							}
						}
					}
				}
			}
			if ($output) {
				echo "<ul id='logins'" . on('mouseover', 'menuOver') . on('mouseout', 'menuOut') . ">\n$output</ul>\n";
			}
		} else {
			$tables = array();
			if ($_POST && !$missing && DB != "") {
				// the SQL command or an action failed in the middle could switch the database or the schema
				connection()->select_db(DB);
				if (support("scheme") && $_GET["ns"] != "") {
					set_schema($_GET["ns"]);
				}
			}
			if ($_GET["ns"] !== "" && !$missing && DB != "") {
				$tables = table_status('', true);
			}
			adminer()->syntaxHighlighting($tables);
			adminer()->databasesPrint($missing);
			$actions = array();
			if (DB == "" || !$missing) {
				if (support("sql")) {
					$actions['sql'] = "<a href='" . h(ME) . "sql='" . bold(isset($_GET["sql"]) && !isset($_GET["import"])) . ">" . lang(79) . "</a>";
					$actions['import'] = "<a href='" . h(ME) . "import='" . bold(isset($_GET["import"])) . ">" . lang(90) . "</a>";
				}
				$actions['dump'] = "<a href='" . h(ME) . "dump=" . url_escape(isset($_GET["table"]) ? $_GET["table"] : $_GET["select"]) . "' id='dump'"
					. bold(isset($_GET["dump"])) . ">" . lang(91) . "</a>";
			}
			$in_db = $_GET["ns"] !== "" && !$missing && DB != "";
			if ($in_db && function_exists('Adminer\alter_table')) {
				$actions['create'] = '<a href="' . h(ME) . 'create="' . bold($_GET["create"] === "") . ">" . lang(92) . "</a>";
			}
			$actions = adminer()->menuActions($actions, $missing);
			echo ($actions ? "<p class='links'>\n" . implode("\n", $actions) . "\n" : "");
			$sections = array(); // the sections and the links of the database and server pages offered by the Ctrl+K box
			if ($in_db) {
				if (function_exists('Adminer\alter_table')) {
					$sections[] = array(lang(92), ME . "create=");
				}
				if (support("view")) {
					$sections[] = array(lang(93), ME . "view=");
				}
				$sections[] = array(lang(85), ME . "schema=");
				$features = array(
					'routine' => array('routines', lang(87)),
					'sequence' => array('sequences', lang(88)),
					'type' => array('user-types', lang(0)),
					'event' => array('events', lang(89)),
				);
				foreach ($features as $feature => $section) {
					if (support($feature)) {
						$sections[] = array($section[1], substr(ME, 0, -1) . "#$section[0]");
					}
				}
			}
			if (DB != "" && !$missing && support("extension")) { // the extensions are on the page of the database without a schema
				$sections[] = array(lang(94), preg_replace('~&ns=[^&]*~', '', ME) . "ns=#extensions");
			}
			$server_pages = array(
				'privileges' => lang(86),
				'processlist' => lang(95),
				'variables' => lang(96),
				'status' => lang(97),
			);
			foreach ($server_pages as $key => $val) {
				if (support($key)) {
					$sections[] = array($val, preg_replace('~&(db|ns)=[^&]*~', '', ME) . "$key=");
				}
			}
			// unshift() - before the links added by plugins, whose hooks run first
			echo ($sections ? script("jumpSections.unshift(..." . json_encode($sections, JSON_UNESCAPED_UNICODE) . ");") : "");
			if ($in_db) {
				if ($tables) {
					adminer()->tablesPrint($tables);
				} else {
					echo "<p class='message'>" . lang(19) . "</p>\n";
				}
			}
		}
	}

	/** Set up syntax highlight for code and <textarea>
	* @param TableStatus[] $tables
	*/
	function syntaxHighlighting(array $tables): void {
		echo script_src(preg_replace("~\\?.*~", "", ME) . "?file=jush.js&version=6.3.4+9812f6ee", true);
		$module = preg_replace('~<(?=/script)~i', '<\\', Driver::jushModule()); // it would close the inline <script>
		// a released driver plugin carries its module inline; unlike jush.js the inline script is not deferred so it has to wait for it
		echo ($module ? script("addEventListener('DOMContentLoaded', () => {\n$module\n});") : "");
		if (support("sql")) {
			echo "<script" . nonce() . ">\n";
			if ($tables) {
				$links = array();
				foreach ($tables as $table => $type) {
					$links[] = js_escape_re($table);
				}
				echo "var jushLinks = { " . JUSH . ":";
				json_row(js_escape(ME) . (support("table") ? "table" : "select") . '=$&', '/\b(?<!\$)(' . implode('|', $links) . ')(?!\$)\b/g', false); // $ is used in PostgreSQL as part of name
				// routines() is slow so it is called only on the pages printing SQL where a routine name can appear
				$sql_pages = array("sql", "check", "event", "procedure", "trigger", "view", "type", "table", "processlist"); // ?function= sets ?procedure=
				if (support("routine") && array_intersect_key($_GET, array_flip($sql_pages))) {
					foreach (routines() as $row) {
						json_row(js_escape(ME) . 'function=' . url_escape($row["SPECIFIC_NAME"]) . '&name=$&', '/\b' . js_escape_re($row["ROUTINE_NAME"]) . '(?=["`\]]?\()/g', false);
					}
				}
				json_row('');
				echo "};\n";
				foreach (array("bac", "bra", "sqlite_quo", "mssql_bra") as $val) {
					echo "jushLinks.$val = jushLinks." . JUSH . ";\n";
				}
				if (array_intersect_key($_GET, array_flip(array("sql", "check", "event", "procedure", "trigger", "view")))) { // the pages editing SQL in a <textarea>
					// a trigger cannot return a result set nor commit, a check constraint is an expression, a view is a single SELECT
					$statements = (isset($_GET["trigger"]) ? array('INSERT INTO', 'UPDATE', 'DELETE FROM')
						: (isset($_GET["check"]) ? array()
						: (isset($_GET["view"]) ? array('SELECT') : null)));
					$autocomplete = Driver::jushAutocomplete($tables, $statements);
					echo ($autocomplete ? "addEventListener('DOMContentLoaded', () => { autocompleter = $autocomplete; });\n" : "");
				}
			}
			echo "</script>\n";
		}
		echo script("syntaxHighlighting('" . doc_version() . "', '" . connection()->flavor . "');");
	}

	/** Print databases list in menu */
	function databasesPrint(string $missing): void {
		if (support("single_db")) {
			return; // there is nothing to choose from, the only database is available in the breadcrumb
		}
		$databases = adminer()->databases();
		if (DB && $databases && !in_array(DB, $databases)) {
			array_unshift($databases, DB);
		}
		echo "<form>\n<p id='dbs'>\n";
		hidden_fields_get();
		$db_events = on('mousedown', 'dbMouseDown') . on('change', 'dbChange');
		echo "<label title='" . lang(17) . "'>" . lang(98) . ": " . ($databases
			? html_select("db", array("" => "") + group_system($databases), DB, $db_events)
			: "<input name='db' value='" . h(DB) . "' autocapitalize='off' size='19'>\n"
		) . "</label>";
		echo "<input type='submit' value='" . lang(31) . "'" . ($databases ? " class='hidden'" : "") . ">\n";
		if (support("scheme")) {
			if ($missing != "db" && DB != "") {
				echo "<br><label>" . lang(16) . ": " . html_select("ns", array("" => "") + group_system(adminer()->schemas(), true), $_GET["ns"], $db_events) . "</label>";
			}
		}
		foreach (array("import", "sql", "schema", "dump", "privileges") as $val) {
			if (isset($_GET[$val])) {
				echo input_hidden($val);
				break;
			}
		}
		echo "</p></form>\n";
	}

	/** Print table list in menu
	* @param string[] $actions
	* @return string[]
	*/
	function menuActions(array $actions, string $missing): array {
		return $actions;
	}

	/** Print table list in menu
	* @param TableStatus[] $tables
	*/
	function tablesPrint(array $tables): void {
		echo "<ul id='tables'" . on('mouseover', 'menuOver') . on('mouseout', 'menuOut') . ">";
		foreach ($tables as $table => $status) {
			$table = "$table"; // do not highlight "0" as active everywhere
			$name = adminer()->tableName($status);
			if ($name != "" && !$status["dependent"]) {
				echo '<li><a href="' . h(ME) . 'select=' . url_escape($table) . '"'
					. bold($_GET["select"] == $table || $_GET["edit"] == $table, "select hover")
					. " title='" . lang(57) . "'>" . lang(13) . "</a> "
				;
				echo (support("table") || support("indexes")
					? '<a href="' . h(ME) . 'table=' . url_escape($table) . '"'
						. bold(
							in_array($table, array($_GET["table"], $_GET["create"], $_GET["indexes"], $_GET["foreign"], $_GET["trigger"], $_GET["check"], $_GET["view"])),
							(is_view($status) ? "view" : "structure")
						)
						. " title='" . lang(58) . "'>$name</a>"
					: "<span>$name</span>"
				) . "\n";
			}
		}
		echo "</ul>\n";
	}

	/** Get server variables
	* @return list<string[]> [[$name, $value]]
	*/
	function showVariables(): array {
		return show_variables();
	}

	/** Get status variables
	* @return list<string[]> [[$name, $value]]
	*/
	function showStatus(): array {
		return show_status();
	}

	/** Get process list
	* @return list<string[]> [$row]
	*/
	function processList(): array {
		return process_list();
	}

	/** Kill a process
	* @param numeric-string $id
	* @return Result|bool
	*/
	function killProcess(string $id) {
		return kill_process($id);
	}

	/** Format a size in bytes of tables, indexes and databases
	* @param float|numeric-string $val
	* @return string HTML code
	*/
	function formatSizeValue($val): string {
		return format_number($val);
	}
}

?>
<?php
class Plugins {
	// these hooks expect the value to be appended to the result
	/** @var true[] */ private static array $append = array(
		'backwardKeys' => true,
		'config' => true,
		'dumpFormat' => true,
		'dumpOutput' => true,
		'editFunctions' => true,
		'editRowPrint' => true,
	);

	/** @var list<object> @visibility protected(set) */ public array $plugins;
	/** @var list<Plugin> @visibility protected(set) */ public array $disabled = array(); // optional plugins switched off
	/** @var string[] @visibility protected(set) */ public array $drivers = array(); // [id => name] of drivers registered by plugins
	/** @var string[] @visibility protected(set) */ public array $driverFiles = array(); // [id => filename] of files which registered a driver
	/** @visibility protected(set) */ public string $error = ''; // HTML
	/** @var list<object>[] */ private array $hooks = array();

	/** Register plugins
	* @param ?mixed[] $plugins object instances or null to autoload plugins from adminer-plugins/, non-objects are reported and skipped
	*/
	function __construct(?array $plugins) {
		$drivers = SqlDriver::$drivers; // bundled drivers, plugin drivers are registered below
		$help = " href='https://www.adminer.org/plugins/#use'" . target_blank();
		if ($plugins === null) {
			$plugins = array();
			$basename = "adminer-plugins";
			if (is_dir($basename)) {
				foreach (glob("$basename/*.php") as $filename) {
					$file_drivers = SqlDriver::$drivers;
					$this->includeOnce($filename);
					foreach (array_diff_key(SqlDriver::$drivers, $file_drivers) as $id => $name) {
						$this->driverFiles[$id] = $filename;
					}
				}
			}
			if (file_exists("$basename.php")) {
				$include = $this->includeOnce("$basename.php"); // example: return array(new AdminerLoginOtp($secret));
				if (is_array($include)) {
					foreach ($include as $key => $plugin) {
						$plugins[is_object($plugin) ? get_class($plugin) : $key] = $plugin;
					}
				} else {
					$this->error .= lang(99, "<b>$basename.php</b>", $help) . "<br>";
				}
			}
			foreach (get_declared_classes() as $class) {
				if (!$plugins[$class] && (preg_match('~^Adminer\w~i', $class) || is_subclass_of($class, 'Adminer\Plugin'))) {
					// we need to use reflection because PHP 7.1 throws ArgumentCountError for missing arguments but older versions issue a warning
					$reflection = new \ReflectionClass($class);
					$constructor = $reflection->getConstructor();
					if ($constructor && $constructor->getNumberOfRequiredParameters()) {
						$this->error .= lang(100, $help, "<b>$class</b>", "<b>$basename.php</b>") . "<br>";
					} else {
						$plugins[$class] = new $class;
					}
				}
			}
		}
		$invalid = array_filter($plugins, function ($plugin) {
			return !is_object($plugin); // e.g. include of a file without return statement evaluates to 1
		});
		if ($invalid) {
			$this->error .= lang(101, $help) . "<br>";
			$plugins = array_diff_key($plugins, $invalid);
		}

		$switched = get_setting("plugins", "adminer_config"); // saved by AdminerConfig
		foreach ($plugins as $key => $plugin) {
			if ($plugin instanceof Plugin && $plugin::$optional) {
				$state = idx($switched, get_class($plugin));
				if ($state !== null ? !$state : !$plugin->enabled) {
					$this->disabled[] = $plugin;
					unset($plugins[$key]);
				}
			}
		}

		$this->drivers = array_diff_key(SqlDriver::$drivers, $drivers);
		$this->plugins = $plugins;

		$adminer = new Adminer;
		$plugins[] = $adminer;
		$reflection = new \ReflectionObject($adminer);
		foreach ($reflection->getMethods() as $method) {
			foreach ($plugins as $plugin) {
				$name = $method->getName();
				if (method_exists($plugin, $name)) {
					$this->hooks[$name][] = $plugin;
				}
			}
		}
	}

	/** Separate function to not overwrite local variables
	* @return mixed whatever the included file returns, 1 if it doesn't return anything
	*/
	function includeOnce(string $filename) {
		return include_once "./$filename";
	}

	/** Get human readable plugin name, e.g. 'Dump Json' from AdminerDumpJson
	* @param object $plugin
	*/
	static function pluginName($plugin): string {
		return preg_replace('~^ Adminer\\\\? ~', '', preg_replace('~[A-Z]~', ' $0', get_class($plugin)));
	}

	/** Get HTML with plugin description and screenshot link
	* @param object $plugin
	*/
	static function describe($plugin): string {
		$description = (method_exists($plugin, 'description') ? $plugin->description() : "");
		if (!$description) {
			$reflection = new \ReflectionObject($plugin);
			if (preg_match('~^/[\s*]+(.+?)(?:\s*\*/)?$~m', $reflection->getDocComment(), $match)) {
				$description = $match[1];
			}
		}
		$screenshot = (method_exists($plugin, 'screenshot') ? $plugin->screenshot() : "");
		return h($description)
			. ($screenshot ? ($description ? " " : "") . "(<a href='" . h($screenshot) . "'" . target_blank() . ">" . lang(102) . "</a>)" : "")
		;
	}

	/** Get checksum of a plugin or design file, ignoring line ends and translations
	* @return string hex crc32
	*/
	static function checksum(string $filename): string {
		$file = str_replace("\r", "", file_get_contents($filename));
		$file = preg_replace('~\n\tprotected \$translations = array\(.*?\n\t\);~s', '', $file);
		return dechex(crc32($file));
	}

	/** Get checksums of files with loaded plugins
	* @return string[] plugin name in key, hex crc32 in value
	*/
	function checksums(): array {
		$filenames = array_values($this->driverFiles);
		foreach ($this->plugins as $plugin) {
			$reflection = new \ReflectionObject($plugin);
			$filenames[] = $reflection->getFileName();
		}
		$return = array();
		foreach ($filenames as $filename) {
			$return[basename($filename, '.php')] = self::checksum($filename);
		}
		return $return;
	}

	/** Get checksums of official plugins shipped with this Adminer version
	* @return string[] plugin name in key, hex crc32
	*/
	static function officialChecksums(): array {
		return array(
			'adminer.js' => 'a0599090',
			'backward-keys' => '1c017d59',
			'before-unload' => '9674d220',
			'config' => 'bd5d79e5',
			'dark-switcher' => '8c201319',
			'database-hide' => 'e304a899',
			'designs' => 'c0a56b18',
			'donation' => '365aa745',
			'dump-alter' => '896b579e',
			'dump-bz2' => 'c0d6de78',
			'dump-date' => '512aad63',
			'dump-json' => 'f8aa6b99',
			'dump-xml' => 'aedd2d3a',
			'dump-zip' => '96882e78',
			'edit-foreign' => 'd04a0ac8',
			'edit-textarea' => 'a178d7d9',
			'editor-setup' => 'a7dc3a37',
			'editor-views' => '5c12b185',
			'enum-option' => 'e9005cb0',
			'file-upload' => 'c73ea1dd',
			'foreign-system' => '634ce119',
			'frames' => 'b0e1d11a',
			'highlight-codemirror' => 'ada4b569',
			'highlight-monaco' => '95cf93b3',
			'highlight-prism' => '19933b19',
			'import-csv' => 'ecdf0092',
			'login-ip' => '57ce81f5',
			'login-otp' => 'd8ae9ea2',
			'login-passkey' => 'c14ec766',
			'login-password-less' => 'e150daac',
			'login-reverse-proxy' => '24558ea2',
			'login-servers' => '3bf04d85',
			'login-ssl' => 'c49b04dc',
			'login-table' => 'f3b6e8e',
			'menu-links' => '55b9b15c',
			'name-patterns' => '84c10d09',
			'remote-color' => 'c5e74631',
			'row-numbers' => 'aed57871',
			'select-email' => 'c33a2661',
			'select-expression' => 'd743138e',
			'select-foreign' => '2c6bb6c3',
			'select-image' => '19dd2499',
			'slugify' => '7b422f0e',
			'sql-gemini' => 'd65d01df',
			'sql-log' => 'b9aa4ea6',
			'sql-url-length' => 'cd70f1a0',
			'table-indexes-structure' => 'e0b1433',
			'table-structure' => 'f71ec61b',
			'tables-filter' => '2729bf7',
			'timeout' => '9e9bce60',
			'version-github' => '627cadf9',
			'version-noverify' => '966937e9',
			'clickhouse' => '1ec1c9b0',
			'elastic' => '9bd4f1c8',
			'firebird' => '995f9b7c',
			'igdb' => 'a37ffc74',
			'imap' => 'da516eab',
			'mongo' => 'aedb499d',
			'redis' => 'c9427c8b',
			'simpledb' => '3777af7',
		);
	}

	/**
	* @param literal-string $name
	* @param mixed[] $params
	* @return mixed
	*/
	function __call(string $name, array $params) {
		$args = array();
		foreach ($params as $key => $val) {
			// some plugins accept params by reference - we don't need to propagate it outside, just to the other plugins
			$args[] = &$params[$key];
		}
		$return = null;
		foreach ($this->hooks[$name] as $plugin) {
			$value = call_user_func_array(array($plugin, $name), $args);
			if ($value !== null) {
				if (!self::$append[$name]) { // non-null value from non-appending method short-circuits the other plugins
					return $value;
				}
				$return = $value + (array) $return;
			}
		}
		return $return;
	}
}

?>
<?php
// the overridable methods don't use return type declarations so that plugins can be compatible with PHP 5
abstract class Plugin {
	/** @var bool */ static $optional = false; // true lets users switch the plugin off and on in AdminerConfig, untyped to allow redeclaring in plugins
	/** @var bool @visibility protected(set) */ public $enabled = true; // default state of an optional plugin
	/** @var array<literal-string, string|list<string>>[] */ protected $translations = array(); // key is language code

	/** Disable an optional plugin by default, users can enable it in AdminerConfig
	* @return $this
	*/
	function disable() {
		$this->enabled = false;
		return $this;
	}

	/** Get plain text plugin description; empty string means to use the first line of class doc-comment
	* @return string
	*/
	function description() {
		return $this->lang('');
	}

	/** Get URL of plugin screenshot
	* @return string
	*/
	function screenshot() {
		return "";
	}

	/** Translate a string from $this->translations; Adminer\lang() doesn't work for single language versions
	* @param literal-string $idf
	* @param float|string $number
	*/
	protected function lang(string $idf, $number = null): string {
		$args = func_get_args();
		$args[0] = idx($this->translations[LANG], $idf) ?: $idf;
		return call_user_func_array('Adminer\lang_format', $args);
	}
}

?>
<?php
/** Require a password verified by Adminer
* Instantiate it in adminer-plugins.php, it must not extend Plugin - Plugins would ask to configure it.
*/
class Password {
	private string $password_hash;
	private ?bool $password_matches = null;

	/** @param string $password_hash result of password_hash() */
	function __construct(string $password_hash) {
		$this->password_hash = $password_hash;
	}

	/** Get plain text description printed in the list of plugins */
	function description(): string {
		return lang(103);
	}

	/** @return array{string, string, string} */
	function credentials(): array {
		$password = get_password();
		// the server doesn't know our password so don't send it - unless the server requires a password, it can be even the same one
		return array(SERVER, $_GET["username"], ($this->passwordMatches($password) && !password_required() ? "" : $password));
	}

	/** @return bool|void */
	function login(string $login, #[\SensitiveParameter] string $password) {
		if ($this->passwordMatches($password)) {
			return true; // we have verified the password ourselves
		}
		if (!Driver::$passwords || !password_required()) {
			return false; // the server would accept any password so only ours counts
		}
	}

	/** Check if the password is the one allowed by this class
	* @param string|false|null $password result of get_password()
	*/
	protected function passwordMatches($password): bool {
		if ($this->password_matches === null) {
			// password_verify() is available since PHP 5.5 and slow by design
			$this->password_matches = (function_exists('password_verify') && password_verify(strval($password), $this->password_hash));
		}
		return $this->password_matches;
	}
}
 // can be used by adminer-plugins.php

Adminer::$instance =
	(function_exists('adminer_object') ? adminer_object() :
	(is_dir("adminer-plugins") || file_exists("adminer-plugins.php") ? new Plugins(null) :
	new Adminer
));

// this is matched by compile.php
?>
<?php
SqlDriver::$drivers = array("server" => "MySQL / MariaDB") + SqlDriver::$drivers;

if (!defined('Adminer\DRIVER')) {
	define('Adminer\DRIVER', "server"); // server - backwards compatibility

	// MySQLi supports everything, MySQL doesn't support multiple result sets, PDO_MySQL doesn't support orgtable
	if (extension_loaded("mysqli") && $_GET["ext"] != "pdo") {
		class Db extends \mysqli {
			/** @var ?Db */ static $instance;
			public $extension = "MySQLi", $flavor = '';

			function __construct() {
				parent::init();
			}

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				mysqli_report(MYSQLI_REPORT_OFF); // stays between requests, required since PHP 8.1
				$port = $server["port"];
				$empty = ("$server[host]$port$server[socket]" == ""); // use the settings from php.ini
				$ssl = adminer()->connectSsl();
				$use_ssl = ($ssl && ($ssl['key'] || $ssl['cert'] || $ssl['ca'] || isset($ssl['verify']))); // the array can hold options for other drivers only
				if ($use_ssl) {
					$this->ssl_set($ssl['key'], $ssl['cert'], $ssl['ca'], '', '');
				}
				$return = @$this->real_connect(
					(!$empty ? $server["host"] : ini_get("mysqli.default_host")),
					(!$empty || $username != "" ? $username : ini_get("mysqli.default_user")),
					(!$empty || $username . $password != "" ? $password : ini_get("mysqli.default_pw")),
					null,
					($port != "" ? intval($port) : ini_get("mysqli.default_port")),
					($port != "" ? null : $server["socket"]),
					($use_ssl ? ($ssl['verify'] !== false ? MYSQLI_CLIENT_SSL : 64) : 0) // 64 - MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT available since PHP 5.6.16
				);
				$this->options(MYSQLI_OPT_LOCAL_INFILE, 0);
				return ($return ? '' : $this->error);
			}

			function set_charset($charset) {
				if ($this->send_charset($charset)) {
					return true;
				}
				// the client library may not support utf8mb4
				$this->send_charset('utf8');
				return $this->query("SET NAMES $charset");
			}

			/** Set the client character set by the API which sends SET NAMES */
			private function send_charset(string $charset): bool {
				return adminer()->executeQuery("SET NAMES $charset", function () use ($charset) {
					return parent::set_charset($charset);
				});
			}

			function select_db($database) {
				// the API sends COM_INIT_DB
				return adminer()->executeQuery("USE " . idf_escape($database), function () use ($database) {
					return parent::select_db($database);
				});
			}

			function query($query, int $result_mode = MYSQLI_STORE_RESULT) {
				// Adminer passes bool $unbuffered, true is MYSQLI_USE_RESULT
				return adminer()->executeQuery($query, function () use ($query, $result_mode) {
					return parent::query($query, $result_mode);
				});
			}

			function multi_query($query) {
				return adminer()->executeQuery($query, function () use ($query) {
					return parent::multi_query($query);
				});
			}

			function next_result() {
				// more_results() - triggers E_STRICT on PHP < 7.4 otherwise; errno - report the error in the next iteration and stop there
				return self::more_results() && (parent::next_result() || $this->errno);
			}

			function quote(string $string): string {
				return "'" . $this->escape_string($string) . "'";
			}

			function inTransaction(): bool {
				return false; // MySQLi exposes no API for it and this class can't extend SqlDb to inherit the default
			}

			function begin(): bool {
				return (method_exists($this, 'begin_transaction') // available since PHP 5.5
					? adminer()->executeQuery("BEGIN", function () {
						return $this->begin_transaction();
					})
					: !!$this->query("BEGIN")
				);
			}

			function commit($flags = 0, $name = null) {
				// the parameters are ignored, MySQLi accepts them only since PHP 5.5
				return adminer()->executeQuery("COMMIT", function () {
					return parent::commit();
				});
			}

			function rollback($flags = 0, $name = null) {
				return adminer()->executeQuery("ROLLBACK", function () {
					return parent::rollback();
				});
			}
		}

	} elseif (extension_loaded("mysql") && !((ini_bool("sql.safe_mode") || ini_bool("mysql.allow_local_infile")) && extension_loaded("pdo_mysql"))) {
		class Db extends SqlDb {
			/** @var resource */ private $link;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				if (ini_bool("mysql.allow_local_infile")) {
					return lang(104, "'mysql.allow_local_infile'", "MySQLi", "PDO_MySQL");
				}
				$port = "$server[port]$server[socket]";
				$name = $server["host"] . ($port != "" ? ":$port" : ""); // host:port | host:/tmp/mysql.sock
				$this->link = @mysql_connect(
					($name != "" ? $name : ini_get("mysql.default_host")),
					($name . $username != "" ? $username : ini_get("mysql.default_user")),
					($name . $username . $password != "" ? $password : ini_get("mysql.default_password")),
					true,
					131072 // CLIENT_MULTI_RESULTS for CALL
				);
				if (!$this->link) {
					return mysql_error();
				}
				$this->server_info = mysql_get_server_info($this->link);
				return '';
			}

			/** Set the client character set */
			function set_charset(string $charset): bool {
				return $this->send_charset($charset) || $this->send_charset('utf8'); // the client library may not support utf8mb4
			}

			/** Set the client character set by the API which sends SET NAMES */
			private function send_charset(string $charset): bool {
				return adminer()->executeQuery("SET NAMES $charset", function () use ($charset) {
					return mysql_set_charset($charset, $this->link);
				});
			}

			function quote(string $string): string {
				return "'" . mysql_real_escape_string($string, $this->link) . "'";
			}

			function select_db(string $database) {
				// the API sends COM_INIT_DB
				return adminer()->executeQuery("USE " . idf_escape($database), function () use ($database) {
					return mysql_select_db($database, $this->link);
				});
			}

			function query(string $query, bool $unbuffered = false) {
				$result = adminer()->executeQuery($query, function () use ($query, $unbuffered) {
					return @($unbuffered ? mysql_unbuffered_query($query, $this->link) : mysql_query($query, $this->link)); // @ - mute mysql.trace_mode
				});
				$this->error = "";
				if (!$result) {
					$this->errno = mysql_errno($this->link);
					$this->error = mysql_error($this->link);
					return false;
				}
				if ($result === true) {
					$this->affected_rows = mysql_affected_rows($this->link);
					$this->info = mysql_info($this->link);
					return true;
				}
				return new Result($result);
			}
		}

		class Result {
			public $num_rows; // number of rows in the result
			/** @var resource */ private $result;
			private int $offset = 0;

			/** @param resource $result */
			function __construct($result) {
				$this->result = $result;
				$this->num_rows = mysql_num_rows($result);
			}

			/** Fetch next row as associative array
			* @return array<?string>|false
			*/
			function fetch_assoc() {
				return mysql_fetch_assoc($this->result);
			}

			/** Fetch next row as numbered array
			* @return list<?string>|false
			*/
			function fetch_row() {
				return mysql_fetch_row($this->result);
			}

			/** Fetch next field
			* @return ResultField native_type is the type name used by the database
			*/
			function fetch_field(): \stdClass {
				$return = mysql_fetch_field($this->result, $this->offset++); // offset required under certain conditions
				$return->orgtable = $return->table;
				$return->native_type = idx(array("string" => "varchar", "real" => "double"), $return->type, $return->type); // the other names match the MySQL types
				return $return;
			}
		}

	} elseif (extension_loaded("pdo_mysql")) {
		class Db extends PdoDb {
			public $extension = "PDO_MySQL";

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$options = array(\PDO::MYSQL_ATTR_LOCAL_INFILE => false);
				if (isset($_GET["select"])) { // we don't have SqlDb::$untrusted here yet
					$options[1012] = false; // 1012 - PDO::MYSQL_ATTR_MULTI_STATEMENTS available since PHP 5.5.21, can be set only when connecting
				}
				$ssl = adminer()->connectSsl();
				if ($ssl) {
					if ($ssl['key']) {
						$options[\PDO::MYSQL_ATTR_SSL_KEY] = $ssl['key'];
					}
					if ($ssl['cert']) {
						$options[\PDO::MYSQL_ATTR_SSL_CERT] = $ssl['cert'];
					}
					if ($ssl['ca']) {
						$options[\PDO::MYSQL_ATTR_SSL_CA] = $ssl['ca'];
					}
					if (isset($ssl['verify'])) {
						$options[\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $ssl['verify'];
					}
				}
				$host = $server["host"];
				$port = $server["port"];
				$socket = $server["socket"];
				return $this->dsn(
					"mysql:charset=utf8" . ($host != "" ? ";host=$host" : '') . ($port != "" ? ";port=$port" : ($socket != "" ? ";unix_socket=$socket" : "")),
					$username,
					$password,
					$options
				);
			}

			function set_charset($charset) {
				return $this->query("SET NAMES $charset"); // the DSN sets utf8 accepted by any server, utf8mb4 needs MySQL 5.5.3
			}

			function select_db(string $database) {
				// database selection is separated from the connection so dbname in DSN can't be used
				return $this->query("USE " . idf_escape($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$this->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, !$unbuffered);
				return parent::query($query, $unbuffered);
			}
		}

	}



	class Driver extends SqlDriver {
		static $extensions = array("MySQLi", "MySQL", "PDO_MySQL");
		static $jush = "sql"; // JUSH identifier

		static $serverSocket = true;

		public $unsigned = array("unsigned", "zerofill", "unsigned zerofill");
		public $functions = array("char_length", "date", "from_unixtime", "lower", "round", "floor", "ceil", "sec_to_time", "time_to_sec", "upper");
		public $grouping = array("avg", "count", "count distinct", "group_concat", "max", "min", "sum");
		public $partitionBy = array("HASH", "LINEAR HASH", "KEY", "LINEAR KEY", "RANGE", "LIST");

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "&", "LIKE", "LIKE %%", "REGEXP", "IN", "BETWEEN", "FIND_IN_SET", "IS NULL", "NOT LIKE", "NOT REGEXP", "NOT IN", "IS NOT NULL", "SQL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			$connection = parent::connect($server, $username, $password);
			if (is_string($connection)) {
				// windows-1252 - the same as MySQL latin1
				if (function_exists('iconv') && !is_utf8($connection) && strlen($s = iconv("windows-1252", "utf-8//IGNORE", $connection)) > strlen($connection)) {
					$connection = $s;
				}
				return $connection;
			}
			$connection->set_charset(charset($connection));
			$connection->query("SET sql_quote_show_create = 1, autocommit = 1");
			$connection->flavor = (preg_match('~MariaDB~', $connection->server_info) ? 'maria' : 'mysql');
			add_driver(DRIVER, ($connection->flavor == 'maria' ? "MariaDB" : "MySQL"));
			return $connection;
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array(
				lang(36) => array("tinyint" => 3, "smallint" => 5, "mediumint" => 8, "int" => 10, "bigint" => 20, "decimal" => 66, "float" => 12, "double" => 21),
				lang(37) => array("date" => 10, "datetime" => 19, "timestamp" => 19, "time" => 10, "year" => 4),
				lang(38) => array("char" => 255, "varchar" => 65535, "tinytext" => 255, "text" => 65535, "mediumtext" => 16777215, "longtext" => 4294967295),
				lang(105) => array("enum" => 65535, "set" => 64),
				lang(39) => array("bit" => 20, "binary" => 255, "varbinary" => 65535, "tinyblob" => 255, "blob" => 65535, "mediumblob" => 16777215, "longblob" => 4294967295),
				lang(41) => array("geometry" => 0, "point" => 0, "linestring" => 0, "polygon" => 0, "multipoint" => 0, "multilinestring" => 0, "multipolygon" => 0, "geometrycollection" => 0),
			);
			$this->insertFunctions = array(
				"char" => "md5/sha1/password/encrypt/uuid",
				"binary" => "md5/sha1",
				"date|time" => "now",
			);
			$this->editFunctions = array(
				number_type() => "+/-",
				"date" => "+ interval/- interval",
				"time" => "addtime/subtime",
				"char|text" => "concat",
			);
			if (min_version('5.7.8', 10.2, $connection)) {
				$this->types[lang(38)]["json"] = 4294967295;
			}
			if (min_version('', 10.7, $connection)) {
				$this->types[lang(38)]["uuid"] = 128;
				$this->insertFunctions['uuid'] = 'uuid';
			}
			if (min_version('', 10.5, $connection)) {
				$this->types[lang(40)]["inet6"] = 39;
				if (min_version('', '10.10', $connection)) {
					$this->types[lang(40)]["inet4"] = 15;
				}
			}
			if (min_version(9, 11.7, $connection)) {
				$this->types[lang(36)]["vector"] = 16383;
			}
			if (min_version(5.7, 10.2, $connection)) {
				$this->generated = array("STORED", "VIRTUAL");
			}
		}

		function unconvertFunction(array $field) {
			return (preg_match("~binary~", $field["type"]) ? "<code class='jush-sql'>UNHEX</code>"
				: ($field["type"] == "bit" ? doc_link(array('sql' => 'bit-value-literals.html'), "<code>b''</code>")
				: ($field["type"] == "vector" ? "<code class='jush-sql'>" . ($this->conn->flavor == 'maria' ? "VEC_FromText" : "STRING_TO_VECTOR") . "</code>"
				: (preg_match("~geom|point|linestring|polygon~", $field["type"]) ? "<code class='jush-sql' title='SRID=4326;POINT(1 2)'>" . (min_version(8) ? "ST_" : "") . "GeomFromText</code>"
				: ""))));
		}

		function insert(string $table, array $set) {
			return ($set ? parent::insert($table, $set) : queries("INSERT INTO " . table($table) . " ()\nVALUES ()"));
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$columns = array_keys(reset($rows));
			$prefix = "INSERT INTO " . table($table) . " (" . implode(", ", $columns) . ") VALUES\n";
			$values = array();
			foreach ($columns as $key) {
				$values[$key] = "$key = VALUES($key)";
			}
			$suffix = "\nON DUPLICATE KEY UPDATE " . implode(", ", $values);
			$values = array();
			$length = 0;
			foreach ($rows as $set) {
				$value = "(" . implode(", ", $set) . ")";
				if ($values && (strlen($prefix) + $length + strlen($value) + strlen($suffix) > 1e6)) { // 1e6 - default max_allowed_packet
					if (!queries($prefix . implode(",\n", $values) . $suffix)) {
						return false;
					}
					$values = array();
					$length = 0;
				}
				$values[] = $value;
				$length += strlen($value) + 2; // 2 - strlen(",\n")
			}
			return queries($prefix . implode(",\n", $values) . $suffix);
		}

		function slowQuery(string $query, int $timeout) {
			if (min_version('5.7.8', '10.1.2')) {
				if ($this->conn->flavor == 'maria') {
					return "SET STATEMENT max_statement_time=$timeout FOR $query";
				} elseif (preg_match('~^(SELECT\b)(.+)~is', $query, $match)) {
					return "$match[1] /*+ MAX_EXECUTION_TIME(" . ($timeout * 1000) . ") */ $match[2]";
				}
			}
		}

		/** Convert column to the value displayed in select
		* @param string $idf escaped column name
		* @param Field $field
		* @return string empty if the value is displayed as it is stored
		*/
		function convertColumn(string $idf, array $field): string {
			if (preg_match("~binary~", $field["type"])) {
				return "HEX($idf)";
			}
			if ($field["type"] == "bit") {
				return "BIN($idf + 0)"; // + 0 is required outside MySQLnd
			}
			if ($field["type"] == "vector") {
				return ($this->conn->flavor == 'maria' ? "VEC_ToText" : "VECTOR_TO_STRING") . "($idf)";
			}
			if (preg_match("~geom|point|linestring|polygon~", $field["type"])) {
				$prefix = (min_version(8) ? "ST_" : "");
				$srid = $prefix . "SRID($idf)";
				return "CONCAT(IF($srid, CONCAT('SRID=', $srid, ';'), ''), $prefix" . "AsWKT($idf))"; // EWKT, WKT doesn't contain SRID
			}
			return "";
		}

		function convertSearch(string $idf, array $val, array $field): string {
			// the searched value is compared with the value displayed in select
			return ($this->convertColumn($idf, $field)
				?: (preg_match('~' . text_type() . '~', $field["type"]) && !preg_match("~^utf8~", $field["collation"]) && preg_match('~[\x80-\xFF]~', $val['val'])
					? "CONVERT($idf USING " . charset($this->conn) . ")"
					: $idf
				)
			);
		}

		function typeName(\stdClass $field): string {
			$name = parent::typeName($field);
			if ($name != "") {
				// PDO_MySQL reports the internal names in upper case, it can't tell text from blob, varchar from varbinary and char from binary
				$types = array(
					"TINY" => "tinyint", "SHORT" => "smallint", "LONG" => "int", "INT24" => "mediumint", "LONGLONG" => "bigint",
					"NEWDECIMAL" => "decimal", "VAR_STRING" => "varchar", "STRING" => "char",
				);
				return idx($types, $name, strtolower($name));
			}
			// MySQLi reports the numbers used in the protocol, https://dev.mysql.com/doc/dev/mysql-server/latest/field__types_8h.html
			$types = array(
				"decimal", "tinyint", "smallint", "int", "float", "double",
				7 => "timestamp", "bigint", "mediumint", "date", "time", "datetime", "year",
				15 => "varchar", "bit",
				242 => "vector",
				245 => "json", "decimal", "enum", "set", "tinytext", "mediumtext", "longtext", "text", "varchar", "char", "geometry",
			);
			$return = idx($types, $field->type, "");
			return ($field->charsetnr == 63 // 63 - binary
				? str_replace(array("text", "varchar", "char"), array("blob", "varbinary", "binary"), $return)
				: $return
			);
		}

		function quoteBinary(string $s): string {
			return "X" . q(bin2hex($s));
		}

		function md5(string $column, array $field) {
			if (is_blob($field) || preg_match('~' . text_type() . '~', $field["type"])) {
				// PHP hashes the value in the connection charset
				return "MD5(" . (is_blob($field) || preg_match("~^utf8~", $field["collation"]) ? $column : "CONVERT($column USING " . charset($this->conn) . ")") . ")";
			}
		}

		function warnings() {
			$result = $this->conn->query("SHOW WARNINGS");
			if ($result && $result->num_rows) {
				ob_start();
				print_select_result($result); // print_select_result() usually needs to print a big table progressively
				return ob_get_clean();
			}
		}

		function errorLine(string $query): int {
			return (preg_match('~ at line (\d+)$~', $this->conn->error, $match) ? (int) $match[1] : 0); // syntax errors end by "near '...' at line 1"
		}

		function tableHelp(string $name, bool $is_view = false) {
			$maria = ($this->conn->flavor == 'maria');
			if (information_schema(DB)) {
				return strtolower(str_replace("_", "-", DB) . "-" . ($maria ? "$name-table/" : str_replace("_", "-", $name) . "-table.html"));
			}
			if (DB == "sys") {
				// x$ views are documented together with the view they are based on
				return ($maria ? "sys-schema/" : strtolower("sys-" . str_replace("_", "-", preg_replace('~^x\$~', '', $name)) . ".html")); //! MariaDB documents each view but the URL is not derivable
			}
			if (DB == "mysql") {
				return ($maria ? "mysql$name-table/" : "system-schema.html"); //! more precise link
			}
		}

		function partitionsInfo(string $table): array {
			$from = "FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = " . q(DB) . " AND TABLE_NAME = " . q($table);
			$result = $this->conn->query("SELECT PARTITION_METHOD, PARTITION_EXPRESSION, PARTITION_ORDINAL_POSITION $from ORDER BY PARTITION_ORDINAL_POSITION DESC LIMIT 1");
			$row = ($result ? $result->fetch_row() : null);
			if (!$row) { // the table doesn't exist
				return array();
			}
			$return = array();
			list($return["partition_by"], $return["partition"], $return["partitions"]) = $row;
			$partitions = get_key_vals("SELECT PARTITION_NAME, PARTITION_DESCRIPTION $from AND PARTITION_NAME != '' ORDER BY PARTITION_ORDINAL_POSITION");
			$return["partition_names"] = array_keys($partitions);
			$return["partition_values"] = array_values($partitions);
			return $return;
		}

		/** @return string[] */
		function checkConstraints(string $table): array {
			$return = parent::checkConstraints($table);
			return ($this->conn->flavor == 'maria' ? $return : array_map('stripslashes', $return)); // MySQL escapes the clause in information_schema once more than SHOW CREATE TABLE, MariaDB doesn't
		}

		function hasCStyleEscapes(): bool {
			static $c_style;
			if ($c_style === null) {
				$sql_mode = get_val("SHOW VARIABLES LIKE 'sql_mode'", 1, $this->conn);
				$c_style = (strpos($sql_mode, 'NO_BACKSLASH_ESCAPES') === false);
			}
			return $c_style;
		}

		function hasEstimatedRows(): bool {
			return true; // InnoDB
		}

		function isSystem(string $db, string $schema = ""): bool {
			return information_schema($db, $schema) || in_array($db, array("mysql", "sys"));
		}

		function lineComment(): string {
			return "#|-- "; // MySQL requires a space after --
		}

		function blockComment(): string {
			// the server executes the content of /*! */, only MariaDB of /*M! */; \z - the rest can be in the next chunk of the file
			return '/\*(?!' . ($this->conn->flavor == 'maria' ? 'M?' : '') . '(?:!|\z))';
		}

		function quoteStart(): string {
			return "`|" . parent::quoteStart();
		}

		function quoteEnd(string $start): string {
			return ($start == '`' ? '`' : parent::quoteEnd($start)); // \ is an ordinary character in ``
		}

		function engines(): array {
			$return = array();
			foreach (get_rows("SHOW ENGINES") as $row) {
				if (preg_match("~YES|DEFAULT~", $row["Support"])) {
					$return[] = $row["Engine"];
				}
			}
			return $return;
		}

		function indexAlgorithms(array $tableStatus): array {
			return (preg_match('~^(MEMORY|NDB)$~', $tableStatus["Engine"]) ? array("HASH", "BTREE") : array());
		}
	}



	/** Escape database identifier */
	function idf_escape(string $idf): string {
		return "`" . str_replace("`", "``", $idf) . "`";
	}

	/** Get escaped table name */
	function table(string $idf): string {
		return idf_escape($idf);
	}

	/** Get list of databases, cached if getting it is slow
	* @return list<string>
	*/
	function get_databases(bool $flush): array {
		$return = get_session("dbs");
		if ($return === null) {
			$query = "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME"; // SHOW DATABASES can be disabled by skip_show_database
			$start = microtime(true);
			$return = ($flush ? slow_query($query) : get_vals($query));
			if (microtime(true) - $start > 0.1) { // cache only a slow list, otherwise it would just get stale
				restart_session();
				set_session("dbs", $return);
				stop_session();
			}
		}
		return $return;
	}

	/** Formulate SQL query with limit
	* @param string $query everything after SELECT
	* @param string $where including WHERE
	*/
	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
	}

	/** Formulate SQL modification query with limit 1
	* @param string $query everything after UPDATE or DELETE
	*/
	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return limit($query, $where, 1, 0, $separator);
	}

	/** Get database collation
	* @param string[][] $collations result of collations()
	*/
	function db_collation(string $db, array $collations): ?string {
		static $return; // the database list asks for each database
		if ($return === null) {
			$return = get_key_vals("SELECT SCHEMA_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA");
		}
		return $return[$db];
	}

	/** Get logged user */
	function logged_user(): string {
		return get_val("SELECT CURRENT_USER()"); // the account matched by the connection, it is used in DEFINER if the clause is omitted
	}

	/** Get tables list
	* @return string[] [$name => $type]
	*/
	function tables_list(): array {
		return get_key_vals("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME");
	}

	/** Count tables in all databases
	* @param list<string> $databases
	* @return int[] [$db => $tables]
	*/
	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			$return[$db] = count(get_vals("SHOW TABLES IN " . idf_escape($db)));
		}
		return $return;
	}

	/** Get table status
	* @param bool $fast return only "Name", "Engine" and "Comment" fields
	* @return array<string, TableStatus>
	*/
	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$query = "SELECT ENGINE AS Engine, TABLE_NAME AS Name, TABLE_COMMENT AS Comment FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() "
			. ($name != "" ? "AND TABLE_NAME = " . q($name) : "ORDER BY Name");
		// the servers return an error instead of the Comment of a table which cannot be opened, MySQL repeats it also in all the following tables
		$schema = array();
		foreach (($fast ? array() : get_rows($query)) as $row) {
			$schema[$row["Name"]] = $row;
		}
		$previous = null;
		foreach (get_rows($fast ? $query : "SHOW TABLE STATUS" . ($name != "" ? " LIKE " . q(addcslashes($name, "%_\\")) : "")) as $row) {
			$original = idx($schema, $row["Name"]);
			if ($original) {
				if ($row["Comment"] !== $original["Comment"] && $row["Comment"] !== $previous) { // an error instead of the comment, the following tables only repeat it
					$row["Error"] = $row["Comment"];
				}
				$previous = $row["Comment"];
				$row["Comment"] = $original["Comment"];
				$row["Engine"] = $original["Engine"]; // MariaDB returns NULL for a table which cannot be opened, unlike information_schema
			}
			if ($row["Engine"] == "InnoDB") {
				// ignore internal comment, unnecessary since MySQL 5.1.21
				$row["Comment"] = preg_replace('~(?:(.+); )?InnoDB free: .*~', '\1', $row["Comment"]);
			}
			if (!isset($row["Engine"])) {
				$row["Comment"] = "";
			}
			if ($name != "") {
				// MariaDB: Table name is returned as lowercase on macOS, so we fix it here.
				$row["Name"] = $name;
			}
			$return[$row["Name"]] = $row;
		}
		return $return;
	}

	/** Find out whether the identifier is view
	* @param TableStatus $table_status
	*/
	function is_view(array $table_status): bool {
		return $table_status["Engine"] === null;
	}

	/** Check if table supports foreign keys
	* @param TableStatus $table_status
	*/
	function fk_support(array $table_status): bool {
		return preg_match('~InnoDB|IBMDB2I' . (min_version(5.6) ? '|NDB' : '') . '~i', $table_status["Engine"]);
	}

	/** Parse type declaration
	* @return array{string, string, string} [type, length, unsigned]
	*/
	function parse_type(string $full_type): array {
		preg_match('~^([^( ]+)(?:\((.+)\))?( unsigned)?( zerofill)?$~', $full_type, $match);
		return array($match[1], $match[2], ltrim($match[3] . $match[4]));
	}

	/** Get information about fields
	* @return Field[]
	*/
	function fields(string $table): array {
		$maria = (connection()->flavor == 'maria');
		$return = array();
		foreach (get_rows("SELECT * FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . q($table) . " ORDER BY ORDINAL_POSITION") as $row) {
			$field = $row["COLUMN_NAME"];
			$type = $row["COLUMN_TYPE"];
			$generation = $row["GENERATION_EXPRESSION"];
			$extra = $row["EXTRA"];
			// https://mariadb.com/kb/en/library/show-columns/, https://github.com/vrana/adminer/pull/359#pullrequestreview-276677186
			preg_match('~^(VIRTUAL|PERSISTENT|STORED)~', $extra, $generated);
			list($type_name, $length, $unsigned) = parse_type($type);
			$default = $row["COLUMN_DEFAULT"];
			$default_sql = false;
			if ($default != "") {
				$quoted = $maria;
				if ($maria) {
					$default_sql = !preg_match("~^('(?:[^'\\\\]|\\\\.|'')*'|NULL|[-+]?[\\d.]+)$~s", $default); // MariaDB quotes strings
				} elseif (preg_match('~text|json~', $type_name) || preg_match('~\bDEFAULT_GENERATED\b~', $extra)) {
					// default value a'b of text column is stored as _utf8mb4\'a\\\'b\' in MySQL, other expressions escape the quotes too
					$default = stripslashes($default);
					$quoted = preg_match("~^(_\\w+)?('(?:[^'\\\\]|\\\\.|'')*')$~s", $default, $match);
					if ($quoted) {
						$default = $match[2];
					} else {
						$default_sql = true;
					}
				} elseif (preg_match("~^[bx]'[\\da-f]*'$~i", $default)) {
					$default_sql = true; // a bit or hex literal can't be quoted
				}
				if ($quoted) {
					$default = ($default == "NULL" ? null : (preg_match("~^'.*'$~s", $default) ? stripslashes(idf_unescape($default)) : $default));
				}
				if (preg_match('~binary~', $type_name) && preg_match("~^(?:0x(\\w*)|x'(\\w*)')$~", $default, $match)) {
					$default = pack("H*", $match[1] . idx($match, 2)); // MySQL reports 0x6162, MariaDB x'6162'
					$default_sql = false;
				}
			}
			$return[$field] = array(
				"field" => $field,
				"full_type" => $type,
				"type" => $type_name,
				"length" => $length,
				"unsigned" => $unsigned,
				"default" => ($generated
					? ($maria ? $generation : stripslashes($generation))
					: $default
				),
				"default_sql" => (!$generated && $default_sql),
				"null" => ($row["IS_NULLABLE"] == "YES"),
				"auto_increment" => ($extra == "auto_increment"),
				// MariaDB reports current_timestamp(), the precision is the length
				"on_update" => (preg_match('~\bon update current_timestamp\b~i', $extra) ? "CURRENT_TIMESTAMP" : ""), //! available since MySQL 5.1.23
				"collation" => $row["COLLATION_NAME"],
				"privileges" => array_flip(explode(",", "$row[PRIVILEGES],where,order")),
				"comment" => $row["COLUMN_COMMENT"],
				"primary" => ($row["COLUMN_KEY"] == "PRI"),
				"generated" => ($generated[1] == "PERSISTENT" ? "STORED" : $generated[1]),
				"srid" => $row["SRS_ID"], // MySQL 8
			);
		}
		return $return;
	}

	/** Get table indexes
	* @return Index[]
	*/
	function indexes(string $table, ?Db $connection2 = null): array {
		$return = array();
		foreach (get_rows("SHOW INDEX FROM " . table($table), $connection2) as $row) {
			$name = $row["Key_name"];
			$return[$name]["type"] = ($name == "PRIMARY" ? "PRIMARY"
				: ($row["Index_type"] == "FULLTEXT" ? "FULLTEXT"
				: ($row["Non_unique"] ? (preg_match('~^(SPATIAL|VECTOR)$~', $row["Index_type"]) ? $row["Index_type"] : "INDEX")
				: "UNIQUE")));
			$return[$name]["columns"][] = $row["Column_name"];
			$return[$name]["lengths"][] = ($row["Index_type"] == "SPATIAL" ? null : $row["Sub_part"]);
			$return[$name]["descs"][] = null;
			$return[$name]["algorithm"] = $row["Index_type"];
		}
		return $return;
	}

	/** Get foreign keys in table
	* @return ForeignKey[]
	*/
	function foreign_keys(string $table): array {
		static $pattern = '(?:`(?:[^`]|``)+`|"(?:[^"]|"")+")';
		$return = array();
		$create_table = get_val("SHOW CREATE TABLE " . table($table), 1);
		if ($create_table) {
			preg_match_all(
				"~CONSTRAINT ($pattern) FOREIGN KEY ?\\(((?:$pattern,? ?)+)\\) REFERENCES ($pattern)(?:\\.($pattern))? \\(((?:$pattern,? ?)+)\\)(?: ON DELETE ("
					. driver()->onActions . "))?(?: ON UPDATE (" . driver()->onActions . "))?~",
				$create_table,
				$matches,
				PREG_SET_ORDER
			);
			foreach ($matches as $match) {
				preg_match_all("~$pattern~", $match[2], $source);
				preg_match_all("~$pattern~", $match[5], $target);
				$return[idf_unescape($match[1])] = array(
					"db" => idf_unescape($match[4] != "" ? $match[3] : $match[4]),
					"table" => idf_unescape($match[4] != "" ? $match[4] : $match[3]),
					"source" => array_map('Adminer\idf_unescape', $source[0]),
					"target" => array_map('Adminer\idf_unescape', $target[0]),
					"on_delete" => ($match[6] ?: "RESTRICT"),
					"on_update" => ($match[7] ?: "RESTRICT"),
				);
			}
		}
		return $return;
	}

	/** Get view SELECT
	* @return array{select:string}
	*/
	function view(string $name): array {
		return array("select" => preg_replace('~^(?:[^`]|`[^`]*`)*\s+AS\s+~isU', '', get_val("SHOW CREATE VIEW " . table($name), 1)));
	}

	/** Get sorted grouped list of collations
	* @return string[][]
	*/
	function collations(): array {
		$return = array();
		foreach (get_rows("SHOW COLLATION") as $row) {
			$return[$row["Charset"]][] = $row["Collation"];
		}
		ksort($return);
		foreach ($return as $key => $val) {
			sort($return[$key]);
		}
		return $return;
	}

	/** Find out if the database or schema is a read-only system catalog */
	function information_schema(string $db, string $schema = ""): bool {
		return ($db == "information_schema")
			|| (min_version(5.5) && $db == "performance_schema");
	}

	/** Get escaped error message */
	function error(): string {
		return h(preg_replace('~^You have an error.*syntax to use~U', "Syntax error", connection()->error));
	}

	/** Create database
	* @return Result
	*/
	function create_database(string $db, string $collation) {
		return queries("CREATE DATABASE " . idf_escape($db) . ($collation ? " COLLATE " . q($collation) : ""));
	}

	/** Drop databases
	* @param list<string> $databases
	*/
	function drop_databases(array $databases): bool {
		$return = apply_queries("DROP DATABASE", $databases, 'Adminer\idf_escape');
		restart_session();
		set_session("dbs", null);
		return $return;
	}

	/** Rename database from DB
	* @param string $name new name
	*/
	function rename_database(string $name, string $collation): bool {
		$return = false;
		if (create_database($name, $collation)) {
			$tables = array();
			$views = array();
			foreach (tables_list() as $table => $type) {
				if ($type == 'VIEW') {
					$views[] = $table;
				} else {
					$tables[] = $table;
				}
			}
			$return = (!$tables && !$views) || move_tables($tables, $views, $name);
			drop_databases($return ? array(DB) : array());
		}
		return $return;
	}

	/** Generate modifier for auto increment column */
	function auto_increment(): string {
		$auto_increment_index = " PRIMARY KEY";
		// don't overwrite primary key by auto_increment
		if ($_GET["create"] != "" && $_POST["auto_increment_col"]) {
			foreach (indexes($_GET["create"]) as $index) {
				if (in_array($_POST["fields"][$_POST["auto_increment_col"]]["orig"], $index["columns"], true)) {
					$auto_increment_index = "";
					break;
				}
				if ($index["type"] == "PRIMARY") {
					$auto_increment_index = " UNIQUE";
				}
			}
		}
		return " AUTO_INCREMENT$auto_increment_index";
	}

	/** Run commands to create or alter table
	* @param string $table "" to create
	* @param string $name new name
	* @param list<array{string, list<string>, string}> $fields of [$orig, $process_field, $after]
	* @param string[] $foreign
	* @param numeric-string|'' $auto_increment
	* @param ?Partitions $partitioning null means remove partitioning
	* @return Result|bool
	*/
	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = array();
		foreach ($fields as $field) {
			if ($field[1]) {
				$default = $field[1][3];
				if (preg_match('~ GENERATED~', $default)) {
					// swap default and null
					$field[1][3] = (connection()->flavor == 'maria' ? "" : $field[1][2]); // MariaDB doesn't support NULL on virtual columns
					$field[1][2] = $default;
				}
				$alter[] = ($table != "" ? ($field[0] != "" ? "CHANGE " . idf_escape($field[0]) : "ADD") : " ") . " " . implode($field[1]) . ($table != "" ? $field[2] : "");
			} else {
				$alter[] = "DROP " . idf_escape($field[0]);
			}
		}
		$alter = array_merge($alter, $foreign);
		$status = ($comment !== null ? " COMMENT=" . q($comment) : "")
			. ($engine ? " ENGINE=" . q($engine) : "")
			. ($collation ? " COLLATE " . q($collation) : "")
			. ($auto_increment != "" ? " AUTO_INCREMENT=$auto_increment" : "")
		;

		if ($partitioning) {
			$partitions = array();
			if ($partitioning["partition_by"] == 'RANGE' || $partitioning["partition_by"] == 'LIST') {
				foreach ($partitioning["partition_names"] as $key => $val) {
					$value = $partitioning["partition_values"][$key];
					//! SQL injection
					$partitions[] = "\n  PARTITION " . idf_escape($val) . " VALUES " . ($partitioning["partition_by"] == 'RANGE' ? "LESS THAN" : "IN") . ($value != "" ? " ($value)" : " MAXVALUE");
				}
			}
			// $partitioning["partition"] can be expression, not only column
			$status .= "\nPARTITION BY $partitioning[partition_by]($partitioning[partition])";
			if ($partitions) {
				$status .= " (" . implode(",", $partitions) . "\n)";
			} elseif ($partitioning["partitions"]) {
				$status .= " PARTITIONS " . (+$partitioning["partitions"]);
			}
		} elseif ($partitioning === null) {
			$status .= "\nREMOVE PARTITIONING";
		}

		if ($table == "") {
			return queries("CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)$status");
		}
		if ($table != $name) {
			$alter[] = "RENAME TO " . table($name);
		}
		if ($status) {
			$alter[] = ltrim($status);
		}
		return ($alter ? queries("ALTER TABLE " . table($table) . "\n" . implode(",\n", $alter)) : true);
	}

	/** Run commands to alter indexes
	* @param string $table escaped table name
	* @param list<array{string, string, 'DROP'|list<string>, 3?: string, 4?: string}> $alter
	*	of ["index type", "name", ["column definition", ...], "algorithm", "condition"] or ["index type", "name", "DROP"]
	* @return Result|bool
	*/
	function alter_indexes(string $table, $alter) {
		$changes = array();
		foreach ($alter as $val) {
			$changes[] = ($val[2] == "DROP"
				? "\nDROP INDEX " . idf_escape($val[1])
				: "\nADD $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . ($val[1] != "" ? idf_escape($val[1]) . " " : "") . "(" . implode(", ", $val[2]) . ")"
			);
		}
		return queries("ALTER TABLE " . table($table) . implode(",", $changes));
	}

	/** Run commands to truncate tables
	* @param list<string> $tables
	*/
	function truncate_tables(array $tables): bool {
		return apply_queries("TRUNCATE TABLE", $tables);
	}

	/** Drop views
	* @param list<string> $views
	* @return Result|bool
	*/
	function drop_views(array $views) {
		return queries("DROP VIEW " . implode(", ", array_map('Adminer\table', $views)));
	}

	/** Drop tables
	* @param list<string> $tables
	* @return Result|bool
	*/
	function drop_tables(array $tables) {
		return queries("DROP TABLE " . implode(", ", array_map('Adminer\table', $tables)));
	}

	/** Move tables to other schema
	* @param list<string> $tables
	* @param list<string> $views
	*/
	function move_tables(array $tables, array $views, string $target): bool {
		$rename = array();
		foreach ($tables as $table) {
			$rename[] = table($table) . " TO " . idf_escape($target) . "." . table($table);
		}
		if (!$rename || queries("RENAME TABLE " . implode(", ", $rename))) {
			$definitions = array();
			foreach ($views as $table) {
				$definitions[table($table)] = view($table);
			}
			connection()->select_db($target);
			$db = idf_escape(DB);
			foreach ($definitions as $name => $view) {
				if (!queries("CREATE VIEW $name AS " . str_replace(" $db.", " ", $view["select"])) || !queries("DROP VIEW $db.$name")) {
					return false;
				}
			}
			return true;
		}
		//! move triggers
		return false;
	}

	/** Copy tables to other schema
	* @param list<string> $tables
	* @param list<string> $views
	*/
	function copy_tables(array $tables, array $views, string $target): bool {
		queries("SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
		foreach ($tables as $table) {
			$name = ($target == DB ? table("copy_$table") : idf_escape($target) . "." . table($table));
			if (
				($_POST["overwrite"] && !queries("\nDROP TABLE IF EXISTS $name"))
				|| !queries("CREATE TABLE $name LIKE " . table($table))
				|| !queries("INSERT INTO $name SELECT * FROM " . table($table))
			) {
				return false;
			}
			foreach (get_rows("SHOW TRIGGERS LIKE " . q(addcslashes($table, "%_\\"))) as $row) {
				$trigger = $row["Trigger"];
				list($event, $of) = trigger_event($row);
				if (
					!queries("CREATE TRIGGER " . ($target == DB ? idf_escape("copy_$trigger") : idf_escape($target) . "." . idf_escape($trigger))
						. " $row[Timing] $event" . ($of != "" ? " $of" : "") . " ON $name FOR EACH ROW\n$row[Statement];")
				) {
					return false;
				}
			}
		}
		foreach ($views as $table) {
			$name = ($target == DB ? table("copy_$table") : idf_escape($target) . "." . table($table));
			$view = view($table);
			if (
				($_POST["overwrite"] && !queries("DROP VIEW IF EXISTS $name"))
				|| !queries("CREATE VIEW $name AS $view[select]") //! USE to avoid db.table
			) {
				return false;
			}
		}
		return true;
	}

	/** Get the trigger events in the Adminer format
	* @param string[] $row row of SHOW TRIGGERS
	* @return array{string, string} [events, columns of UPDATE OF]
	*/
	function trigger_event(array $row): array {
		$events = explode(",", $row["Event"]); // MariaDB 12 returns a comma separated list
		$return = array();
		foreach (array("DELETE", "INSERT", "UPDATE") as $event) { // UPDATE is the last one, only it can be followed by OF
			if (in_array($event, $events)) {
				$return[] = $event;
			}
		}
		$return = implode(" OR ", $return);
		// SHOW TRIGGERS doesn't return the columns of UPDATE OF, SHOW CREATE TRIGGER returns the original statement
		if (
			in_array("UPDATE", $events) && min_version('', '12.0.1')
			&& preg_match('~\s(?:BEFORE|AFTER)\s+(.+?)\s+ON\s~is', get_val("SHOW CREATE TRIGGER " . idf_escape($row["Trigger"]), 2), $match)
			&& preg_match('~\bOF\s+(.+)~is', $match[1], $of)
		) {
			return array("$return OF", $of[1]);
		}
		return array($return, "");
	}

	/** Get information about trigger
	* @param string $name trigger name
	* @return Trigger empty if the trigger doesn't exist
	*/
	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array();
		}
		$rows = get_rows("SHOW TRIGGERS WHERE `Trigger` = " . q($name));
		$return = reset($rows);
		if ($return) {
			list($return["Event"], $return["Of"]) = trigger_event($return);
		}
		return ($return ?: array());
	}

	/** Get defined triggers
	* @return array{0: string, 1: string, 2?: array{ns: string, function: string, name: string}}[] [$timing, $event, $routine]
	*/
	function triggers(string $table): array {
		$return = array();
		foreach (get_rows("SHOW TRIGGERS LIKE " . q(addcslashes($table, "%_\\"))) as $row) {
			list($event) = trigger_event($row);
			$return[$row["Trigger"]] = array($row["Timing"], $event);
		}
		return $return;
	}

	/** Get trigger options
	* @return array{Timing: list<string>, Event: list<string>, Type: list<string>}
	*/
	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER"),
			"Event" => (min_version('', '12.0.1')
				? array(
					"INSERT", "UPDATE", "UPDATE OF", "DELETE",
					"INSERT OR UPDATE", "INSERT OR UPDATE OF", "DELETE OR INSERT", "DELETE OR UPDATE", "DELETE OR UPDATE OF",
					"DELETE OR INSERT OR UPDATE", "DELETE OR INSERT OR UPDATE OF",
				)
				: array("INSERT", "UPDATE", "DELETE")
			),
			"Type" => array("FOR EACH ROW"),
		);
	}

	/** Get information about stored routine
	* @param 'FUNCTION'|'PROCEDURE' $type
	* @return Routine|array{} empty if the routine doesn't exist
	*/
	function routine(string $name, string $type): array {
		$rows = get_rows("SELECT PARAMETER_NAME, DTD_IDENTIFIER, PARAMETER_MODE, COLLATION_NAME" . (support("routine_default") ? ", PARAMETER_DEFAULT" : "") . "
FROM information_schema.PARAMETERS
WHERE SPECIFIC_SCHEMA = DATABASE() AND ROUTINE_TYPE = '$type' AND SPECIFIC_NAME = " . q($name) . "
ORDER BY ORDINAL_POSITION");
		$fields = array();
		foreach ($rows as $row) {
			$full_type = $row["DTD_IDENTIFIER"];
			list($type_name, $length, $unsigned) = parse_type($full_type);
			$fields[] = array(
				"field" => $row["PARAMETER_NAME"],
				"type" => $type_name,
				"length" => $length,
				"unsigned" => $unsigned,
				"null" => true,
				"full_type" => $full_type,
				"inout" => ($type == "FUNCTION" ? "" : $row["PARAMETER_MODE"]), // FUNCTION parameters are always IN
				"collation" => $row["COLLATION_NAME"],
				"default" => $row["PARAMETER_DEFAULT"],
			);
		}
		$return = connection()->query("SELECT
	ROUTINE_COMMENT comment,
	ROUTINE_DEFINITION definition,
	LOWER(EXTERNAL_LANGUAGE) language,
	IF(DEFINER = CURRENT_USER(), '', DEFINER) definer,
	IF(IS_DETERMINISTIC = 'YES', 'DETERMINISTIC', 'NOT DETERMINISTIC') is_deterministic,
	SQL_DATA_ACCESS data_access,
	CONCAT('SQL SECURITY ', SECURITY_TYPE) security
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = '$type' AND ROUTINE_NAME = " . q($name))->fetch_assoc(); // the aliases must not be reserved words, e.g. DETERMINISTIC is
		if (!$return) {
			return array();
		}
		// ROUTINE_DEFINITION has the string literals unescaped ('\\' becomes '\'), SHOW CREATE has the original body starting on a new line
		if ($return['language'] != 'javascript' && preg_match('~^[^\'"]+(?=[\'"])~', $return['definition'], $match)) {
			$create = get_val("SHOW CREATE $type " . idf_escape($name), 2);
			$pos = strpos($create, "\n$match[0]");
			if ($pos) {
				$return['definition'] = substr($create, $pos + 1);
			}
		}
		$return['options'] = array(
			"DEFINER" => $return['definer'], // empty for the logged user so that the routine can be created by anyone
			"DETERMINISTIC" => $return['is_deterministic'],
			"SQL_DATA_ACCESS" => $return['data_access'],
			"SQL_SECURITY" => $return['security'],
			"COMMENT" => $return['comment'],
		);
		if ($fields && $fields[0]['field'] == '') {
			$return['returns'] = array_shift($fields);
		}
		$return['fields'] = $fields;
		/** @phpstan-var Routine */
		return $return;
	}

	/** Get list of routines
	* @return list<string[]> ["SPECIFIC_NAME" => , "ROUTINE_NAME" => , "ROUTINE_TYPE" => , "DTD_IDENTIFIER" => ]
	*/
	function routines(): array {
		return get_rows("SELECT SPECIFIC_NAME, ROUTINE_NAME, ROUTINE_TYPE, DTD_IDENTIFIER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()");
	}

	/** Get available routine languages
	* @return string[] language => syntax highlighting language of the definition
	*/
	function routine_languages(): array {
		return (min_version(9, 99) // JavaScript requires the MLE component available in MySQL Enterprise Edition and HeatWave, there's no way to detect it
			? array("sql" => "sql", "javascript" => "js") // js - the module is not shipped so the definition stays unhighlighted
			: array() // "SQL" is not required
		);
	}

	/** Get available routine characteristics
	* @param 'FUNCTION'|'PROCEDURE' $routine
	* @return array<string, list<string>> SQL keyword => allowed clauses, the first one is the default; an empty list means a free text
	*/
	function routine_options(string $routine): array {
		return array(
			"DEFINER" => array(),
			"DETERMINISTIC" => array("NOT DETERMINISTIC", "DETERMINISTIC"),
			"SQL_DATA_ACCESS" => array("CONTAINS SQL", "NO SQL", "READS SQL DATA", "MODIFIES SQL DATA"),
			"SQL_SECURITY" => array("SQL SECURITY DEFINER", "SQL SECURITY INVOKER"),
			"COMMENT" => array(),
		);
	}

	/** Get routine signature
	* @param Routine $row
	*/
	function routine_id(string $name, array $row): string {
		return idf_escape($name);
	}

	/** Get last auto increment ID
	* @param Result|bool $result
	*/
	function last_id($result): string {
		return get_val("SELECT LAST_INSERT_ID()"); // mysql_insert_id() truncates bigint
	}

	/** Explain select
	* @return Result
	*/
	function explain(Db $connection, string $query) {
		return $connection->query("EXPLAIN " . (min_version(5.7) ? "" : "PARTITIONS ") . $query);
	}

	/** Get approximate number of rows
	* @param TableStatus $table_status
	* @param list<string> $where
	* @return numeric-string|null null if approximate number can't be retrieved
	*/
	function found_rows(array $table_status, array $where) {
		return ($where || $table_status["Engine"] != "InnoDB" ? null : $table_status["Rows"]);
	}

	/** Get SQL command to create table */
	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$return = get_val("SHOW CREATE TABLE " . table($table), 1);
		// lower_case_table_names=1 lowercases the name here, the other statements in the export use $table
		$return = preg_replace('~(?<=^CREATE TABLE )`(?:[^`]|``)+`~', addcslashes(table($table), '\\$'), $return);
		if (!$auto_increment) {
			$return = preg_replace('~(\n\)[^\n]*?) AUTO_INCREMENT=\d+~', '\1', $return); // \n) - the table options, not a comment
		}
		return $return;
	}

	/** Get SQL command to truncate table */
	function truncate_sql(string $table): string {
		return "TRUNCATE " . table($table);
	}

	/** Get SQL command to change database */
	function use_sql(string $database, string $style = ""): string {
		$name = idf_escape($database);
		$return = "";
		if (preg_match('~CREATE~', $style) && ($create = get_val("SHOW CREATE DATABASE $name", 1))) {
			set_utf8mb4($create);
			if ($style == "DROP+CREATE") {
				$return = "DROP DATABASE IF EXISTS $name;\n";
			}
			$return .= "$create;\n";
		}
		return $return . "USE $name";
	}

	/** Get SQL commands to create triggers */
	function trigger_sql(string $table): string {
		$return = "";
		foreach (get_rows("SHOW TRIGGERS LIKE " . q(addcslashes($table, "%_\\")), null, "-- ") as $row) {
			list($row["Event"], $row["Of"]) = trigger_event($row);
			$return .= "\n" . create_trigger(" ON " . table($row["Table"]), $row + array("Type" => "FOR EACH ROW")) . ";\n"; // the second ; is the delimiter
		}
		return $return;
	}

	/** Get server variables
	* @return list<string[]> [[$name, $value]]
	*/
	function show_variables(): array {
		return get_rows("SHOW VARIABLES");
	}

	/** Get status variables
	* @return list<string[]> [[$name, $value]]
	*/
	function show_status(): array {
		return get_rows("SHOW STATUS");
	}

	/** Get process list
	* @return list<string[]> [$row]
	*/
	function process_list(): array {
		return get_rows("SHOW FULL PROCESSLIST");
	}

	/** Convert field in select and edit
	* @param Field $field
	* @return string empty if the value is displayed as it is stored
	*/
	function convert_field(array $field): string {
		return driver()->convertColumn(idf_escape($field["field"]), $field);
	}

	/** Convert value in edit after applying functions back
	* @param Field $field
	* @param string $return SQL expression
	*/
	function unconvert_field(array $field, string $return): string {
		if (preg_match("~binary~", $field["type"])) {
			$return = "UNHEX($return)";
		}
		if ($field["type"] == "bit") {
			$return = "CONVERT(b$return, UNSIGNED)";
		}
		if ($field["type"] == "vector") {
			$return = (connection()->flavor == 'maria' ? "VEC_FromText" : "STRING_TO_VECTOR") . "($return)";
		}
		if (preg_match("~geom|point|linestring|polygon~", $field["type"])) {
			$srid = +$field["srid"]; // the stored value can't be used because the column is empty in INSERT
			if (preg_match("~^'SRID=(\\d+);(.*)~is", $return, $match)) {
				$srid = $match[1];
				$return = "'$match[2]";
			}
			$return = (min_version(8) ? "ST_" : "") . "GeomFromText($return, $srid)";
		}
		return $return;
	}

	/** Check whether a feature is supported, the features are listed in docs/developing.md#driver-capabilities
	* @param literal-string $feature
	*/
	function support(string $feature): bool {
		return preg_match(
			'~^(comment|columns|copy|database|drop_col|dump|event|indexes|kill|privileges|move_col|procedure|processlist|routine|sql|status|table|trigger|variables|view'
				. (min_version(8) ? '|descidx' : '')
				. (min_version('8.0.16', '10.2.1') ? '|check' : '')
				. (min_version(8, 99) ? '|fast_status' : '') // MySQL 8 reads table stats from the data dictionary; MariaDB still opens all tables
				. (min_version(99, '11.8') ? '|routine_default' : '')
				. ')$~',
			$feature
		);
	}

	/** Kill a process
	* @param numeric-string $id
	* @return Result|bool
	*/
	function kill_process(string $id) {
		return queries("KILL " . number($id));
	}

	/** Get maximum number of connections
	* @return numeric-string
	*/
	function max_connections(): string {
		return get_val("SELECT @@max_connections");
	}

	// Not used is MySQL but checked in compile.php:

	/** Get user defined types
	* @param bool $extensions include types created by extensions
	* @return string[] [$id => $name]
	*/
	function types(bool $extensions = false): array {
		return array();
	}

	/** Get values of user defined type */
	function type_values(int $id): string {
		return "";
	}

	/** Get definition of user defined type
	* @param int $id type ID
	* @return array{kind:string, definition:string}
	*/
	function type_definition(int $id): array {
		// kind is 'b' base, 'c' composite, 'd' domain, 'e' enum, 'r' range
		// definition is the part of CREATE TYPE or CREATE DOMAIN after the name, empty if the type can't be expressed
		return array("kind" => "", "definition" => "");
	}

	/** Get existing schemas
	* @return list<string>
	*/
	function schemas(): array {
		return array();
	}

	/** Get current schema */
	function get_schema(): string {
		return "";
	}

	/** Set current schema
	* @phpstan-impure other drivers have side effects
	*/
	function set_schema(string $schema, ?Db $connection2 = null): bool {
		return true;
	}

	/** Get comment of a schema */
	function schema_comment(string $schema): string {
		return "";
	}

	/** Set comment of a schema, empty to remove it */
	function set_schema_comment(string $schema, string $comment): bool {
		return true;
	}
}
 // must be included as last driver

define('Adminer\JUSH', Driver::$jush);
define('Adminer\SERVER', "" . $_GET[DRIVER]); // read from pgsql=localhost, '' means default server
define('Adminer\DB', "$_GET[db]"); // for the sake of speed and size
define(
	'Adminer\ME',
	preg_replace('~\?.*~', '', relative_uri()) . '?'
		. (sid() ? SID . '&' : '')
		. ($_GET["ext"] ? "ext=" . url_escape($_GET["ext"]) . '&' : '')
		. (isset($_GET[DRIVER]) ? DRIVER . "=" . url_escape(SERVER) . '&' : '') // no parameter means the default driver at the default server
		. (isset($_GET["username"]) ? "username=" . url_escape($_GET["username"]) . '&' : '')
		// an empty db= means the list of databases in a driver with a single database, the same way as an empty ns= means the database overview
		. (isset($_GET["db"]) ? 'db=' . url_escape(DB) . '&' . (isset($_GET["ns"]) ? "ns=" . url_escape($_GET["ns"]) . "&" : "") : '')
);

if (isset($_GET["manifest"])) {
	?>
<?php
// served before the authentication because the manifest is fetched without connecting to a database
header("Content-Type: application/manifest+json; charset=utf-8");
header("Cache-Control: no-cache"); // the manifest depends on the host and the language
echo json_encode(adminer()->manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
exit;

}

?>
<?php
/** Print HTML header
* @param string $title used in title, breadcrumb and heading, should be HTML escaped
* @param mixed $breadcrumb ["key" => "link", "key2" => ["link", "desc"]], "#section" of the database page, null for nothing, false for driver only, true for driver and server
* @param string $title2 used after colon in title and heading, should be HTML escaped
* @param bool|string $not_found the object in the URL doesn't exist - print only the error and finish the page, a string is passed to page_footer()
* @param string $doc HTML code of doc_link()
*/
function page_header(string $title, string $error = "", $breadcrumb = array(), string $title2 = "", $not_found = false, string $doc = ""): void {
	if ($not_found) {
		header("HTTP/1.1 404 Not Found");
		$error = ($error ?: lang(106)); // the error of the driver is more specific
	}
	page_headers();
	if (is_ajax() && $error) {
		page_messages($error);
		exit;
	}
	if (!ob_get_level()) {
		ob_start('ob_gzhandler', 4096);
	}
	$title_all = $title . ($title2 != "" ? ": $title2" : "");
	$title_page = strip_tags($title_all . (SERVER != "" && SERVER != "localhost" ? h(" - " . SERVER) : "") . " - " . adminer()->name());
	// initial-scale=1 is the default but Chrome 134 on iOS is not able to zoom out without it
	?>
<!DOCTYPE html>
<html lang='<?php echo LANG; ?>' dir='<?php echo lang(107); ?>' class='<?php echo lang(107); ?> nojs'>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<meta name="robots" content="noindex">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $title_page; ?></title>
<link rel="stylesheet" href="<?php echo h(preg_replace("~\\?.*~", "", ME) . "?file=default.css&version=6.3.4+9812f6ee"); ?>">
<?php

	$css = adminer()->css();
	if (is_int(key($css))) { // legacy return value
		$css = array_fill_keys($css, 'light');
	}
	$has_light = in_array('light', $css) || in_array('', $css);
	$has_dark = in_array('dark', $css) || in_array('', $css);
	$dark = ($has_light
		? ($has_dark ? null : false) // both styles - autoswitching, only adminer.css - light
		: ($has_dark ?: null) // only adminer-dark.css - dark, neither - autoswitching
	);
	$media = " media='(prefers-color-scheme: dark)'";
	if ($dark !== false) {
		echo "<link rel='stylesheet'" . ($dark ? "" : $media) . " href='" . h(preg_replace("~\\?.*~", "", ME) . "?file=dark.css&version=6.3.4+9812f6ee") . "'>\n";
	}
	echo "<meta name='color-scheme' content='" . ($dark === null ? "light dark" : ($dark ? "dark" : "light")) . "'>\n";

	echo script_src(preg_replace("~\\?.*~", "", ME) . "?file=functions.js&version=6.3.4+9812f6ee");
	if (adminer()->head($dark)) {
		echo "<link rel='icon' href='data:image/gif;base64,"
			. "R0lGODlhEAAQAJEAAAQCBPz+/PwCBAROZCH5BAEAAAAALAAAAAAQABAAAAI2hI+pGO1rmghihiUdvUBnZ3XBQA7f05mOak1RWXrNq5nQWHMKvuoJ37BhVEEfYxQzHjWQ5qIAADs='>\n";
		echo "<link rel='apple-touch-icon' href='" . h(preg_replace("~\\?.*~", "", ME) . "?file=logo.svg&version=6.3.4+9812f6ee") . "'>\n";
	}
	if (adminer()->manifest()) {
		// crossorigin sends the cookies so that the manifest is in the selected language, the URL is without parameters to be the same on all pages
		echo "<link rel='manifest' href='" . h(preg_replace('~\?.*~', '', ME) . "?manifest=") . "' crossorigin='use-credentials'>\n";
	}
	foreach ($css as $url => $mode) {
		$attrs = ($mode == 'dark' && !$dark
			? $media
			: ($mode == 'light' && $has_dark ? " media='(prefers-color-scheme: light)'" : "")
		);
		echo "<link rel='stylesheet'$attrs href='" . h($url) . "'>\n";
	}
	echo "\n<body class='";
	adminer()->bodyClass();
	echo "'>\n";
	// the event handlers and the <html> classes are registered by functions.js
	echo script((isset($_COOKIE["adminer_version"]) || !adminer()->verifyVersion() ? "" : "onload = partial(verifyVersion, '" . VERSION . "');\n") . "
const offlineMessage = '" . js_escape(lang(108)) . "';
const numberFormat = '" . js_escape(lang(6)) . "';
const numberDigits = '" . js_escape(lang(7)) . "';
const urlSeparators = '" . js_escape(ini_get("arg_separator.input")) . "';");
	echo "<div id='help' class='jush-" . JUSH . " jsonly hidden'" . on('mouseover', 'helpKeep') . on('mouseout', 'helpMouseout') . "></div>\n";
	// #breadcrumb is inside #content for the skins, aria-owns moves it with the form of its search box in front of the main landmark for screen readers
	echo ($breadcrumb !== null ? "<div aria-owns='breadcrumb jump-form'></div>\n" : "");
	echo "<div id='content' role='main'>\n";
	echo "<span id='menuopen' class='jsonly'" . on('click', 'menuToggle') . "><button title='" . lang(109) . "' class='icon icon-move' aria-expanded='false'></button></span>\n";
	if ($breadcrumb !== null) {
		$jump = (class_exists('Adminer\Db') && connection()); // not on the page reporting a missing extension
		$link = substr(preg_replace('~\b(username|db|ns)=[^&]*&~', '', ME), 0, -1);
		echo '<p id="breadcrumb" role="navigation">' . ($jump ? jump_input() : '') . '<a href="' . h($link ?: ".") . '">' . get_driver(DRIVER) . '</a> » ';
		$link = substr(preg_replace('~&(db|ns)=[^&]*~', '', ME), 0, -1);
		$server = adminer()->serverName(SERVER);
		$server = ($server != "" ? $server : lang(48));
		if ($breadcrumb === false) {
			echo "$server\n";
		} else {
			echo "<a href='" . h($link . (DB != "" && support("single_db") ? "&db=" : "")) . "' accesskey='1' title='Alt+Shift+1'>$server</a> » ";
			$section = "";
			if (is_string($breadcrumb)) {
				$section = $breadcrumb;
				$breadcrumb = array();
			}
			if ($_GET["ns"] != "" || (DB != "" && is_array($breadcrumb))) {
				$db_link = "$link&db=" . url_escape(DB) . (support("scheme") ? "&ns=" : "") . (support("single_table") ? "&select=" : "");
				echo '<a href="' . h($db_link . ($_GET["ns"] == "" ? $section : "")) . '">' . h(DB) . '</a> » '; // with ns, the database link leads to the list of schemas
			}
			if (is_array($breadcrumb)) {
				if ($_GET["ns"] != "") {
					echo '<a href="' . h(substr(ME, 0, -1) . $section) . '">' . h($_GET["ns"]) . '</a> » ';
				}
				foreach ($breadcrumb as $key => $val) {
					$desc = (is_array($val) ? $val[1] : h($val));
					if ($desc != "") {
						echo "<a href='" . h(ME . "$key=") . url_escape(is_array($val) ? $val[0] : $val) . "'>$desc</a> » ";
					}
				}
			}
			echo "$title\n";
		}
		if ($jump) {
			// the fields are outside of #breadcrumb because <form> would close <p>
			echo "<form id='jump-form'>\n";
			hidden_fields_get();
			echo (DB != "" ? input_hidden("db", DB) : "");
			echo (isset($_GET["ns"]) ? input_hidden("ns", $_GET["ns"]) : "");
			echo "</form>\n";
			echo script("jumpSetup();");
		}
	}
	echo "<h2 id='title'>$title_all$doc</h2>\n";
	echo "<div id='ajaxstatus' role='status' class='jsonly'></div>\n";
	restart_session();
	page_messages($error);
	adminer()->serviceWorker();
	$databases = &get_session("dbs");
	if (DB != "" && $databases && !in_array(DB, $databases, true)) {
		$databases = null;
	}
	stop_session();
	define('Adminer\PAGE_HEADER', 1);
	// let the browser download the CSS and JS while we are running the queries for the page body
	ob_flush();
	flush();
	if ($not_found) {
		page_footer($not_found === true ? "" : $not_found);
		exit;
	}
}

/** Print the script maintaining the service worker caching the static files */
function service_worker(): void {
	$register = has_passwords(); // the worker belongs to all connections at once, so it is removed only after logging out of the last one; the login form must not register it back
	$code = ($register
		? "navigator.serviceWorker.register('" . js_escape(preg_replace('~\?.*~', '', ME) . "?file=worker.js&version=6.3.4+9812f6ee") . "', {scope: location.pathname}).catch(() => {});"
		: "navigator.serviceWorker.getRegistration().then(registration => registration && registration.unregister());
	caches.keys().then(keys => keys.forEach(key => key.startsWith('adminer-') && caches.delete(key)));"
	);
	echo script("if (navigator.serviceWorker) {\n\t$code\n}");
}

/** Check whether any connection is logged in */
function has_passwords(): bool {
	foreach ((array) $_SESSION["pwds"] as $servers) {
		foreach ($servers as $usernames) {
			foreach ($usernames as $password) {
				if ($password !== null) { // logging out sets the password to null, it doesn't remove the key
					return true;
				}
			}
		}
	}
	return false;
}

/** Send HTTP headers */
function page_headers(): void {
	header("Content-Type: text/html; charset=utf-8");
	header("Cache-Control: no-cache");
	header("X-Frame-Options: deny"); // ClickJacking protection in IE8, Safari 4, Chrome 2, Firefox 3.6.9
	header("X-XSS-Protection: 0"); // prevents introducing XSS in IE8 by removing safe parts of the page
	header("X-Content-Type-Options: nosniff");
	header("Referrer-Policy: origin-when-cross-origin");
	foreach (adminer()->csp(csp()) as $csp) {
		$header = array();
		foreach ($csp as $key => $val) {
			$header[] = "$key $val";
		}
		header("Content-Security-Policy: " . implode("; ", $header));
	}
	adminer()->headers();
}

/** Get Content Security Policy headers
* @return list<string[]> of arrays with directive name in key, allowed sources in value
*/
function csp(): array {
	return array(
		array(
			// 'self' is a fallback for browsers not supporting 'strict-dynamic', 'unsafe-inline' is a fallback for browsers not supporting 'nonce-'
			"script-src" => "'self' 'unsafe-inline' 'nonce-" . get_nonce() . "' 'strict-dynamic'",
			"connect-src" => "'self' https://www.adminer.org",
			"frame-src" => "https://www.adminer.org", // version check without JS
			"object-src" => "'none'",
			"base-uri" => "'none'",
			"form-action" => "'self'",
		),
	);
}

/** Get names and checksums of the used designs
* @return array<string, string[]> filename in key, [design name, hex crc32] in value, name is empty for designs without the marker
*/
function design_checksums(): array {
	$used = array();
	foreach (array_keys(adminer()->css()) as $url) {
		$used[preg_replace('~\?.*~', '', $url)] = true;
	}
	$return = array();
	foreach (array("adminer.css", "adminer-dark.css") as $filename) {
		if ($used[$filename] && file_exists($filename)) {
			preg_match('~^/\* Adminer design ([-\w]+) \*/~', file_get_contents($filename), $match);
			$return[$filename] = array((string) $match[1], Plugins::checksum($filename));
		}
	}
	return $return;
}

/** Get checksums of official designs shipped with this Adminer version
* @return string[] design name with filename in key, hex crc32 in value
*/
function official_design_checksums(): array {
	return array(
		'adminer-dark/adminer-dark.css' => 'a26bcd7b',
		'brade/adminer.css' => 'be4161f0',
		'bueltge/adminer.css' => '1a8f00b4',
		'cpanel/adminer.css' => '59ce604e',
		'dracula/adminer-dark.css' => 'cfaf61dd',
		'esterka/adminer.css' => '1f805f36',
		'flat/adminer.css' => '49a61af9',
		'galkaev/adminer-dark.css' => '16c46f94',
		'haeckel/adminer.css' => '147a3565',
		'hever/adminer.css' => 'c9d1d11c',
		'konya/adminer.css' => '2b409696',
		'lavender-light/adminer.css' => 'bf03f5d7',
		'lucas-sandery/adminer.css' => '6596353',
		'mancave/adminer-dark.css' => 'd9169f12',
		'mvt/adminer.css' => 'ebd3afdc',
		'nette/adminer.css' => 'a8babfc5',
		'ng9/adminer.css' => '488583cf',
		'nicu/adminer.css' => 'bded6cdf',
		'pappu687/adminer.css' => 'b58d128c',
		'paranoiq/adminer.css' => '64d27e5',
		'pepa-linha/adminer.css' => 'baf25f0',
		'pokorny/adminer.css' => 'ee9eea6d',
		'price/adminer.css' => '81be9a85',
		'rmsoft/adminer.css' => '6cd4a237',
		'rmsoft_blue-dark/adminer.css' => '32102a8',
		'rmsoft_blue/adminer.css' => '7d8d5b18',
		'win98/adminer.css' => 'd20077a7',
	);
}

/** Get HTML displaying a new version even without JavaScript
* @return string noscript iframe or empty string
*/
function version_iframe(): string {
	return (isset($_COOKIE["adminer_version"]) || !adminer()->verifyVersion()
		? ""
		: "<noscript><iframe sandbox src='https://www.adminer.org/version/?current=" . VERSION . "&amp;noscript=1'></iframe></noscript>"
	);
}

/** Get a CSP nonce
* @return string Base64 value
*/
function get_nonce(): string {
	static $nonce;
	if (!$nonce) {
		$nonce = base64_encode(rand_string());
	}
	return $nonce;
}

/** Print flash and error messages */
function page_messages(string $error): void {
	$uri = preg_replace('~^[^?]*~', '', $_SERVER["REQUEST_URI"]);
	$messages = idx($_SESSION["messages"], $uri);
	if ($messages) {
		echo "<div class='message'>" . implode("</div>\n<div class='message'>", $messages) . "</div>" . script("messagesPrint();");
		unset($_SESSION["messages"][$uri]);
	}
	if ($error) {
		echo "<div class='error'>$error</div>\n";
	}
	if (adminer()->error) { // separate <div>
		echo "<div class='error'>" . adminer()->error . "</div>\n";
	}
}

/** Print HTML footer
* @param ''|'auth'|'db'|'ns' $missing
*/
function page_footer(string $missing = ""): void {
	echo "</div>\n\n<div id='foot' class='foot'>\n<div id='menu' role='navigation' aria-label='" . lang(109) . "'>\n";
	adminer()->navigation($missing);
	echo "</div>\n";
	if ($missing != "auth") {
		?>
<form method="post">
<p class="logout">
<span title="<?php echo lang(50); ?>"><?php echo h($_GET["username"]) . "\n"; ?></span>
<input type='submit' name='logout' value='<?php echo lang(110); ?>' id='logout'>
<?php echo adminer()->donation() . "\n"; ?>
<?php echo input_token(); ?>
</form>
<?php
	}
	echo "</div>\n\n";
	echo script("setupSubmitHighlight(document);");
}

?>
<?php
/** PHP implementation of XXTEA encryption algorithm
* @author Ma Bingyao <andot@ujn.edu.cn>
* @link http://www.coolcode.cn/?action=show&id=128
*/

function int32(int $n): int {
	while ($n >= 2147483648) {
		$n -= 4294967296;
	}
	while ($n <= -2147483649) {
		$n += 4294967296;
	}
	return (int) $n;
}

/**
* @param int[] $v
*/
function long2str(array $v, bool $w): string {
	$s = '';
	foreach ($v as $val) {
		$s .= pack('V', $val);
	}
	if ($w) {
		return substr($s, 0, end($v));
	}
	return $s;
}

/**
* @return int[]
*/
function str2long(string $s, bool $w): array {
	$v = array_values(unpack('V*', str_pad($s, 4 * ceil(strlen($s) / 4), "\0")));
	if ($w) {
		$v[] = strlen($s);
	}
	return $v;
}

function xxtea_mx(int $z, int $y, int $sum, int $k): int {
	return int32((($z >> 5 & 0x7FFFFFF) ^ $y << 2) + (($y >> 3 & 0x1FFFFFFF) ^ $z << 4)) ^ int32(($sum ^ $y) + ($k ^ $z));
}

/** Cipher
* @param string $str plain-text password
* @return string binary cipher
*/
function encrypt_string(string $str, string $key): string {
	if ($str == "") {
		return "";
	}
	$key = array_values(unpack("V*", pack("H*", md5($key))));
	$v = str2long($str, true);
	$n = count($v) - 1;
	$z = $v[$n];
	$y = $v[0];
	$q = floor(6 + 52 / ($n + 1));
	$sum = 0;
	while ($q-- > 0) {
		$sum = int32($sum + 0x9E3779B9);
		$e = $sum >> 2 & 3;
		for ($p=0; $p < $n; $p++) {
			$y = $v[$p + 1];
			$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
			$z = int32($v[$p] + $mx);
			$v[$p] = $z;
		}
		$y = $v[0];
		$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
		$z = int32($v[$n] + $mx);
		$v[$n] = $z;
	}
	return long2str($v, false);
}

/** Decipher
* @param string $str binary cipher
* @return string|false plain-text password
*/
function decrypt_string(string $str, string $key) {
	if ($str == "") {
		return "";
	}
	if (!$key) {
		return false;
	}
	$key = array_values(unpack("V*", pack("H*", md5($key))));
	$v = str2long($str, false);
	$n = count($v) - 1;
	$z = $v[$n];
	$y = $v[0];
	$q = floor(6 + 52 / ($n + 1));
	$sum = int32($q * 0x9E3779B9);
	while ($sum) {
		$e = $sum >> 2 & 3;
		for ($p=$n; $p > 0; $p--) {
			$z = $v[$p - 1];
			$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
			$y = int32($v[$p] - $mx);
			$v[$p] = $y;
		}
		$z = $v[$n];
		$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
		$y = int32($v[0] - $mx);
		$v[0] = $y;
		$sum = int32($sum - 0x9E3779B9);
	}
	return long2str($v, true);
}

?>
<?php
$permanent = array();
if ($_COOKIE["adminer_permanent"]) {
	foreach (explode(" ", $_COOKIE["adminer_permanent"]) as $val) {
		list($key) = explode(":", $val);
		$permanent[$key] = $val;
	}
}

function add_invalid_login(): void {
	$base = get_temp_dir() . "/adminer-invalid";
	// adminer-invalid may not be writable by us, try the files with random suffixes
	foreach (glob("$base*") ?: array($base) as $filename) {
		$fp = file_open_lock($filename);
		if ($fp) {
			break;
		}
	}
	if (!$fp) {
		$fp = file_open_lock("$base-" . rand_string());
	}
	if (!$fp) {
		return;
	}
	$invalids = json_decode(stream_get_contents($fp), true);
	$time = time();
	if ($invalids) {
		foreach ($invalids as $ip => $val) {
			if ($val[0] < $time) {
				unset($invalids[$ip]);
			}
		}
	}
	$invalid = &$invalids[adminer()->bruteForceKey()];
	if (!$invalid) {
		$invalid = array($time + 30*60, 0); // active for 30 minutes
	}
	$invalid[1]++;
	file_write_unlock($fp, json_encode($invalids));
}

/** @param string[] $permanent */
function check_invalid_login(array &$permanent): void {
	$invalids = array();
	foreach (glob(get_temp_dir() . "/adminer-invalid*") as $filename) {
		$fp = file_open_lock($filename);
		if ($fp) {
			$invalids = json_decode(stream_get_contents($fp), true);
			file_unlock($fp);
			break;
		}
	}
	$key = adminer()->bruteForceKey();
	/** @var array{int, int} */
	$invalid = idx($invalids, $key, array());
	$next_attempt = ($invalid[1] > 29 ? $invalid[0] - time() : 0); // allow 30 invalid attempts
	if ($next_attempt > 0) { //! do the same with permanent login
		$error = lang(111, ceil($next_attempt / 60));
		if ($_SERVER["HTTP_X_FORWARDED_FOR"] != "" && $key == $_SERVER["REMOTE_ADDR"]) {
			// the requests are proxied but the attempts are grouped by the address of the proxy
			$error .= '<br>' . lang(112,
				'<b>login-reverse-proxy</b>',
				" href='https://www.adminer.org/plugins/?version=" . VERSION . "'" . target_blank()
			);
		}
		auth_error($error, $permanent, false); // the credentials are not verified at all when the attempts are exhausted
	}
}

/** Check if the server requires a password, i.e. it doesn't connect without it */
function password_required(): bool {
	// call only when the server is known to be reachable, otherwise it looks like a server requiring a password
	static $return;
	if ($return === null) {
		$return = (bool) get_session("password_required"); // assign before credentials() which can call this function again
		if (!$return) {
			$credentials = adminer()->credentials();
			$return = !is_object(Driver::connect($credentials[0], $credentials[1], ""));
			if ($return) { // we don't remember the opposite - a server can start requiring a password
				set_session("password_required", true);
			}
		}
	}
	return $return;
}

/** Get a link to instructions for protecting Adminer by a password
* @param ?string $password null to generate a random password
* @return string HTML code
*/
function require_password_link(?string $password): string {
	$more_options = "<a href='https://www.adminer.org/password/'" . target_blank() . ">" . lang(113) . "</a>";
	if (!function_exists('password_hash')) { // available since PHP 5.5
		return " $more_options";
	}
	$plugin_password = ($password !== null ? $password : base64_encode(substr(hex2bin(rand_string()), 0, 12)));
	$hash = password_hash($plugin_password, PASSWORD_DEFAULT);
	$filename = "adminer-plugins.php";
	$exists = file_exists("adminer-plugins.php"); // we would overwrite it, it can also hold another sensitive information
	if ($exists) {
		$instructions = ($password !== null
			? lang(114, "<b>$filename</b>")
			: lang(115, "<b>$filename</b>", "<b>$plugin_password</b>")
		);
	} else {
		$filename = "<button name='password_less' value='" . h($hash) . "' class='link'>$filename</button>"; // downloads the file, POST so that a crafted link can't offer the attacker's password
		$instructions = ($password !== null
			? lang(116, $filename)
			: lang(117, $filename, "<b>$plugin_password</b>")
		);
	}
	$line = "\t<a>new</a> Adminer\\Password(<span class='jush-apo'>'" . h($hash) . "'</span>),";
	$return = "<p>$instructions
<pre><code class='jush'>" . ($exists ? $line : "&lt;?php\n<a>return</a> <a>array</a>(\n$line\n);") . "</code></pre>
<p>$more_options
";
	return " <a href='#password-less' class='toggle'>" . lang(118) . "</a>
<div id='password-less' class='hidden'>" . ($exists ? $return : "<form method='post'>\n" . $return . input_token() . "</form>") . "</div>";
}

if (preg_match('~^[-\w$./]+$~', $_POST["password_less"]) && verify_token()) { // the file offered by require_password_link()
	header("Content-Type: application/octet-stream");
	header("Content-Disposition: attachment; filename=adminer-plugins.php");
	echo "<?php\nreturn array(\n\tnew Adminer\\Password('$_POST[password_less]'),\n);\n";
	exit;
}

$auth = $_POST["auth"];
if ($auth && (!adminer()->verifyLoginToken() || verify_token())) { // the token is verified here because the login is processed before the general check
	session_regenerate_id(); // defense against session fixation
	$vendor = $auth["driver"];
	$server = $auth["server"];
	$username = $auth["username"];
	$password = (string) $auth["password"];
	$db = $auth["db"];
	set_password($vendor, $server, $username, $password);
	$_SESSION["db"][$vendor][$server][$username][$db] = true;
	if ($auth["permanent"]) {
		$key = implode("-", array_map('base64_encode', array($vendor, $server, $username, $db)));
		$private = adminer()->permanentLogin(true);
		$permanent[$key] = "$key:" . base64_encode($private ? encrypt_string($password, $private) : "");
		cookie("adminer_permanent", implode(" ", $permanent));
	}
	if (
		!array_diff(array_keys($_POST), array("auth", "token")) // nothing else was posted, so there is no action to perform after the login
		|| $vendor != DRIVER
		|| $server != SERVER
		|| $username !== $_GET["username"] // "0" == "00"
		|| $db != DB
	) {
		redirect(auth_url($vendor, $server, $username, $db));
	}

} elseif ($_POST["logout"] && (!$_SESSION["token"] || verify_token())) {
	Driver::disconnect();
	foreach (array("pwds", "db", "dbs", "queries") as $key) {
		set_session($key, null);
	}
	unset_permanent($permanent);
	redirect(
		substr(preg_replace('~\b(username|db|ns)=[^&]*&~', '', ME), 0, -1),
		lang(119) . ' ' . lang(120, " href='https://www.adminer.org/donation/'" . target_blank())
	);

} elseif ($permanent && !$_SESSION["pwds"]) {
	session_regenerate_id();
	$private = adminer()->permanentLogin();
	foreach ($permanent as $key => $val) {
		list(, $cipher) = explode(":", $val);
		list($vendor, $server, $username, $db) = array_map('base64_decode', explode("-", $key));
		set_password($vendor, $server, $username, decrypt_string(base64_decode($cipher), $private));
		$_SESSION["db"][$vendor][$server][$username][$db] = true;
	}
}

/** Remove credentials from permanent login
* @param string[] $permanent
*/
function unset_permanent(array &$permanent): void {
	foreach ($permanent as $key => $val) {
		list($vendor, $server, $username, $db) = array_map('base64_decode', explode("-", $key));
		if ($vendor == DRIVER && $server == SERVER && $username == $_GET["username"] && $db == DB) {
			unset($permanent[$key]);
		}
	}
	cookie("adminer_permanent", implode(" ", $permanent));
}

/** Render an error message and a login form
* @param string $error HTML
* @param string[] $permanent
* @return never
*/
function auth_error(string $error, array &$permanent, bool $invalid_login = true) {
	$session_name = session_name();
	if (isset($_GET["username"])) {
		header("HTTP/1.1 403 Forbidden"); // 401 requires sending WWW-Authenticate header
		if (($_COOKIE[$session_name] || $_GET[$session_name]) && !$_SESSION["token"]) {
			$error = lang(121);
		} elseif ($invalid_login && ($password = get_password()) !== null) { // no credentials means no failed login, any page can send the visitor here by a cross-site request with ?username=
			restart_session();
			add_invalid_login();
			if ($password === false) {
				$error .= ($error ? '<br>' : '') . lang(122,
					target_blank(),
					'<code>permanentLogin()</code>'
				);
			}
			set_password(DRIVER, SERVER, $_GET["username"], null);
			unset_permanent($permanent);
		}
	}
	if (!$_COOKIE[$session_name] && $_GET[$session_name] && ini_bool("session.use_only_cookies")) {
		$error = lang(123);
	}
	$params = session_get_cookie_params();
	cookie("adminer_key", ($_COOKIE["adminer_key"] ?: rand_string()), $params["lifetime"]);
	if (!is_string($_SESSION["token"])) { // an integer in sessions from Adminer 6.3.0 and older
		$_SESSION["token"] = rand_string(); // this is for next attempt
	}
	page_header(lang(52), $error, null);
	echo "<form method='post'>\n";
	echo "<div>";
	// expired session; a cross-site POST would be performed after the login, a missing Sec-Fetch-Site doesn't exclude it
	if ($_SERVER["HTTP_SEC_FETCH_SITE"] == "same-origin" && hidden_fields($_POST, array("auth", "token"))) {
		echo "<p class='message'>" . lang(124) . "\n";
	}
	echo input_token(); // after hidden_fields() which can print the token of the expired session
	echo "</div>\n";
	adminer()->loginForm();
	echo "</form>\n";
	page_footer("auth");
	exit;
}

if (isset($_GET["username"]) && !class_exists('Adminer\Db')) {
	unset($_SESSION["pwds"][DRIVER]);
	unset_permanent($permanent);
	page_header(lang(125), lang(126, implode(", ", Driver::$extensions)), false);
	page_footer("auth");
	exit;
}

$connection = '';
if (isset($_GET["username"]) && is_string(get_password())) {
	check_invalid_login($permanent);
	$credentials = adminer()->credentials();
	$connection = Driver::connect($credentials[0], $credentials[1], $credentials[2]);
	if (is_object($connection)) {
		Db::$instance = $connection;
		Driver::$instance = new Driver($connection);
		if ($connection->flavor) {
			save_settings(array("vendor-" . DRIVER . "-" . SERVER => get_driver(DRIVER)));
		}
	}
}

$login = null;
if (!is_object($connection) || ($login = adminer()->login($_GET["username"], get_password())) !== true) {
	$error = (is_string($connection) ? nl_br(h($connection)) : (is_string($login) ? $login : lang(32)))
		. (preg_match('~^ | $~', get_password()) ? '<br>' . lang(127) : '');
	auth_error($error, $permanent);
}

if ($_POST["logout"] && $_SESSION["token"] && !verify_token()) {
	page_header(lang(110), lang(128));
	page_footer("db");
	exit;
}

if (!is_string($_SESSION["token"])) {
	$_SESSION["token"] = rand_string(); // defense against cross-site request forgery
}
stop_session(true);

/** @var string */ $error = ''; // HTML
if ($_POST) {
	if (!verify_token()) {
		header("HTTP/1.1 403 Forbidden");
		$error = lang(128) . ' ' . lang(129);
	}

} elseif ($_SERVER["REQUEST_METHOD"] == "POST") {
	// posted form with no data means that post_max_size exceeded because Adminer always sends token at least
	// this branch is not reached with display_startup_errors (on by default since PHP 8.0) because printing the PHP warning about it prevents starting the session
	header("HTTP/1.1 413 Content Too Large");
	$error = lang(130, "<b>post_max_size</b>");
	if (isset($_GET["sql"])) {
		$error .= ' ' . lang(131);
	}
}

?>
<?php
// This file is not used in Adminer Editor.

/** Print select result
* @param Result $result
* @param string[] $orgtables
* @param int|numeric-string $limit
* @param-out int $limit the number of printed rows
* @param bool $edit allow modifying the values by Ctrl+click, the caller must print the result inside a form
* @param-out bool $edit whether at least one value can be modified
* @return string[] $orgtables
*/
function print_select_result($result, ?Db $connection2 = null, array $orgtables = array(), &$limit = 0, &$edit = false): array {
	// the same table can be joined more than once so everything is keyed by the alias, not by the original table
	$links = array(); // colno => alias - create links from these columns
	$indexes = array(); // alias => array(column => colno) - primary keys
	$columns = array(); // alias => array(column => ) - not selected columns in primary key
	$tables = array(); // alias => orgtable
	$primary = array(); // orgtable => array(column => ) - primary key of each table, the aliases share it
	$editable = array(); // colno => array(alias, orgname, is_text) - columns which can be modified
	$types = array(); // colno => type name - used to display the value
	$return = array(); // table => orgtable - mapping to use in EXPLAIN
	$modify = $edit; // $edit is used also for the output value
	$edit = false;
	for ($i=0; (!$limit || $i < $limit) && is_array($row = $result->fetch_row()); $i++) { // a row without columns is an empty array
		if (!$i) {
			echo "<div class='scrollable'>\n";
			echo "<table class='nowrap odds'" . ($modify
				? on('click', 'tableClick') . on('dblclick', 'tableClick') . on('keydown', 'editingKeydown')
				: ""
			) . ">\n";
			echo "<thead><tr>";
			for ($j=0; $j < count($row); $j++) {
				$field = $result->fetch_field();
				$name = $field->name;
				$table = (isset($field->table) ? $field->table : "");
				$orgtable = (isset($field->orgtable) ? $field->orgtable : "");
				$orgname = (isset($field->orgname) ? $field->orgname : $name);
				$type_name = driver()->typeName($field);
				if ($orgtables && JUSH == "sql") { // MySQL EXPLAIN
					$links[$j] = ($name == "table" ? "table=" : ($name == "possible_keys" ? "indexes=" : null));
				} elseif ($orgtable != "") {
					$alias = ($table != "" ? $table : $orgtable); // the drivers not reporting the alias can't tell the aliases apart
					if ($table != "") {
						$return[$table] = $orgtable;
					}
					if (!isset($indexes[$alias])) {
						if (!isset($primary[$orgtable])) {
							// find primary key in each table
							$primary[$orgtable] = array();
							foreach (indexes($orgtable, $connection2) as $index) {
								if ($index["type"] == "PRIMARY") {
									$primary[$orgtable] = array_flip($index["columns"]);
									break;
								}
							}
						}
						$tables[$alias] = $orgtable;
						$indexes[$alias] = $primary[$orgtable];
						$columns[$alias] = $primary[$orgtable];
					}
					if (isset($columns[$alias][$orgname])) {
						unset($columns[$alias][$orgname]);
						$indexes[$alias][$orgname] = $j;
						$links[$j] = $alias;
					} elseif ($modify && isset($field->orgname) && $field->db == DB && !is_blob(array("type" => $type_name))) {
						// the value can be identified only by the drivers reporting the original names, in practice only MySQLi
						$editable[$j] = array($alias, $orgname, preg_match('~text|json|lob~', $type_name));
					}
				}
				$types[$j] = $type_name;
				echo "<th title='" . h(trim(($orgtable != "" ? "$orgtable.$orgname" : ($field->name != $orgname ? $orgname : "")) . " " . $type_name)) . "'>" . h($name)
					. ($orgtables ? doc_link(array(
						'sql' => "explain-output.html#explain_" . strtolower($name),
						'mariadb' => "explain/#the-columns-in-explain-select",
					)) : "")
				;
			}
			foreach ($editable as $j => $cell) {
				if ($columns[$cell[0]]) { // the row is identifiable only if the whole primary key is selected
					unset($editable[$j]);
				}
			}
			echo "<tbody>\n";
		}
		$idfs = array(); // alias => identifier of the row in it, null if a key column is NULL
		foreach ($indexes as $alias => $index) {
			if ($index && !$columns[$alias]) {
				$idf = "";
				foreach ($index as $col => $j) {
					if ($row[$j] === null) { // NULL is ambiguous
						$idf = null;
						break;
					}
					$idf .= "&where[" . url_escape(bracket_escape($col)) . "]=" . url_escape($row[$j]);
				}
				$idfs[$alias] = $idf;
			}
		}
		echo "<tr>";
		foreach ($row as $key => $val) {
			$link = "";
			if (isset($links[$key])) {
				if ($orgtables && JUSH == "sql") { // MySQL EXPLAIN
					$table = $row[array_search("table=", $links)];
					$link = ME . $links[$key] . url_escape($orgtables[$table] != "" ? $orgtables[$table] : $table);
				} elseif (idx($idfs, $links[$key]) !== null) {
					$link = ME . "edit=" . url_escape($tables[$links[$key]]) . $idfs[$links[$key]];
				}
			}
			// the binary values are not converted to hexadecimal as in select
			$html = select_value($val, $link, array('type' => (preg_match('~binary~', $types[$key]) ? 'blob' : $types[$key])), null);
			$attrs = "";
			$cell = idx($editable, $key);
			if ($cell && idx($idfs, $cell[0]) !== null && is_utf8($val)) {
				$edit = true;
				// the same value can be displayed in more rows so it is identified by an attribute instead of by an ID
				$attrs = " data-name='" . h("val[" . bracket_escape($tables[$cell[0]]) . "][" . bracket_escape(substr($idfs[$cell[0]], 1)) . "][" . bracket_escape($cell[1]) . "]")
					. "' data-text='" . ($cell[2] ? 1 : 0) . "'"
					. (html_entity_decode(strip_tags($html), ENT_QUOTES, "UTF-8") !== $val ? " data-value='" . h($val) . "'" : "") // NULL or a text changed by a plugin in selectVal()
				;
			}
			echo "<td" . (preg_match(number_type(), $types[$key]) ? " class='number'" : "") . "$attrs>$html";
		}
	}
	$limit = $i;
	echo ($i ? "</table>\n</div>" : "<p class='message'>" . lang(22)) . "\n";
	return $return;
}

/** Print SQL <textarea> tag
* @param string|list<array{string}> $value
* @param int $error_line line with an error counted from 1, printed in data-error-line for the syntax highlighters to mark it
*/
function textarea(string $name, $value, int $rows = 10, int $cols = 80, string $jush = JUSH, int $error_line = 0, string $labelled_by = ""): void {
	echo "<textarea name='" . h($name) . "' rows='$rows' cols='$cols' class='sqlarea jush-" . h($jush) . "' spellcheck='false' wrap='off'"
		. ($error_line ? " data-error-line='$error_line'" : "")
		. ($labelled_by ? " aria-labelledby='$labelled_by'" : "")
		. ">\n" // \n to preserve the leading newline
	;
	if (is_array($value)) {
		foreach ($value as $val) { // not implode() to save memory
			echo h($val[0]) . "\n\n\n"; // $val == array($query, $time, $elapsed)
		}
	} else {
		echo h($value);
	}
	echo "</textarea>";
}

/** Generate HTML <select> or <input> if $options are empty
* @param string[] $options
*/
function select_input(string $attrs, array $options, ?string $value = "", string $placeholder = ""): string {
	if ($options && $value != "" && !isset($options[$value])) {
		$options = array($value => $value) + $options; // e.g. ORDER BY COUNT(*)
	}
	$tag = ($options ? "select" : "input"); //! a change handler in $attrs fires only on blur for the input, it should use input
	return "<$tag$attrs" . ($options
		? "><option value=''>$placeholder" . optionlist($options, $value, true) . "</select>"
		: " size='10' value='" . h($value) . "' placeholder='$placeholder'>"
	);
}

/** Print one row in JSON object
* @param string $key or "" to close the object
* @param string|int $val
*/
function json_row(string $key, $val = null, bool $escape = true): void {
	static $first = true;
	if ($first) {
		echo "{";
	}
	if ($key != "") {
		echo ($first ? "" : ",") . "\n\t\"" . addcslashes($key, "\r\n\t\"\\/") . '": ' . ($val !== null ? ($escape ? '"' . addcslashes($val, "\r\n\"\\/") . '"' : $val) : 'null');
		$first = false;
	} else {
		echo "\n}\n";
		$first = true;
	}
}

/** Get the collations of all charsets in a single list
* @return list<string>
*/
function flat_collations(): array {
	$collations = collations();
	return (is_array(reset($collations)) ? call_user_func_array('array_merge', array_values($collations)) : $collations);
}

/** Print table columns for type edit
* @param Field $field
* @param list<string> $collations
* @param string[] $foreign_keys
* @param list<string> $extra_types extra types to prepend
*/
function edit_type(string $key, array $field, array $collations, array $foreign_keys = array(), array $extra_types = array()): void {
	$type = (string) $field["type"]; // the type is not set when creating a function
	echo "<td><select name='" . h($key) . "[type]' class='type' aria-labelledby='label-type'" . on_help_value() . ">";
	if ($type && !array_key_exists($type, driver()->types()) && !isset($foreign_keys[$type]) && !in_array($type, $extra_types)) {
		$extra_types[] = $type;
	}
	$structured_types = driver()->structuredTypes();
	if ($foreign_keys) {
		$structured_types[lang(132)] = $foreign_keys;
	}
	echo optionlist(array_merge($extra_types, $structured_types), $type);
	echo "</select><td>";
	echo "<input name='" . h($key) . "[length]' value='" . h($field["length"]) . "' size='3'"
		. (!$field["length"] && preg_match('~var(char|binary)$~', $type) ? " class='required'" : "") //! type="number" with enabled JavaScript
		. " aria-labelledby='label-length'>";
	echo "<td class='options'>";
	echo ($collations
		? "<input list='collations' name='" . h($key) . "[collation]'" . option_types($type, '(' . text_type() . ')$')
			. " value='" . h($field["collation"]) . "' placeholder='(" . lang(133) . ")'>"
		: ''
	);
	echo (driver()->unsigned
		? "<select name='" . h($key) . "[unsigned]'" . option_types($type, '^$|' . number_type()) . '><option>' // ^$ - the type is not known yet
			. optionlist(driver()->unsigned, $field["unsigned"]) . '</select>'
		: ''
	);
	echo (isset($field['on_update']) ? "<select name='" . h($key) . "[on_update]'" . option_types($type, 'timestamp|datetime') . '>' // MySQL supports datetime since 5.6.5
		. optionlist(array("" => "(" . lang(134) . ")", "CURRENT_TIMESTAMP"), (preg_match('~^CURRENT_TIMESTAMP~i', $field["on_update"]) ? "CURRENT_TIMESTAMP" : $field["on_update"]))
		. '</select>' : ''
	);
	echo ($foreign_keys
		? "<select name='" . h($key) . "[on_delete]'" . option_types($type, '`') . "><option value=''>(" . lang(135) . ")"
			. optionlist(explode("|", driver()->onActions), $field["on_delete"]) . "</select>"
		: ""
	);
}

/** Get attributes of an option displayed only for some column types
* @param string $type current column type
* @param string $types regular expression matching the column types displaying the option
* @return string HTML attributes including the leading space
*/
function option_types(string $type, string $types): string {
	// the expression is printed for editingTypeChange() which re-evaluates it after changing the type
	return " data-types='" . h($types) . "'" . (preg_match("~$types~", $type) ? "" : " class='hidden'");
}

/** Filter length value including enums */
function process_length(?string $length): string {
	if (JUSH == "mssql" && preg_match('~^\s*\(?\s*max\s*\)?\s*$~i', $length)) {
		return "(max)"; // the maximum length of varchar, nvarchar and varbinary
	}
	if (JUSH == "oracle" && preg_match('~^\s*\(?\s*(\d+)\s+(CHAR|BYTE)\s*\)?\s*$~i', $length, $match)) {
		return "($match[1] " . strtoupper($match[2]) . ")"; // the length semantics of varchar2 and char
	}
	if (JUSH == "oracle" && preg_match('~^\s*\(?\s*\*\s*,\s*(-?\d+)\s*\)?\s*$~', $length, $match)) {
		return "(*,$match[1])"; // the maximum precision of number, e.g. INTEGER is NUMBER(*,0)
	}
	$enum_length = driver()->enumLength;
	return (preg_match("~^\\s*\\(?\\s*$enum_length(?:\\s*,\\s*$enum_length)*+\\s*\\)?\\s*\$~", $length) && preg_match_all("~$enum_length~", $length, $matches)
		? "(" . implode(",", $matches[0]) . ")"
		: preg_replace('~^[0-9].*~', '(\0)', preg_replace('~[^-0-9,+()[\]]~', '', $length))
	);
}

/** Create the list of values of the IN operator in select
* @return string SQL expression in parentheses
*/
function process_in(string $val): string {
	$val = preg_replace('~^\s*\(\s*(.*?)\s*\)\s*$~s', '\1', $val); // the parentheses are optional
	// quoted values can contain a comma; they are unquoted and quoted again because backslash escapes a quote only in some databases
	$quoted = "'(?:[^']|'')*+'";
	$items = (preg_match("~^\\s*$quoted(?:\\s*,\\s*$quoted)*+\\s*\$~", $val) && preg_match_all("~$quoted~", $val, $matches)
		? array_map('Adminer\idf_unescape', $matches[0])
		: array_map('trim', explode(",", $val))
	);
	// the values are quoted also if they are numbers, an unquoted number can't be compared with a text column
	return "(" . implode(", ", array_map('Adminer\q', $items)) . ")";
}

/** Create the range of the BETWEEN operator in select
* @return string SQL expression "min AND max", "NULL AND NULL" matching nothing if $val isn't two values separated by AND
*/
function process_between(string $val): string {
	// quoted values can contain AND; they are unquoted and quoted again because backslash escapes a quote only in some databases
	$quoted = "('(?:[^']|'')*+')";
	$range = (preg_match("~^\\s*$quoted\\s+AND\\s+$quoted\\s*\$~i", $val, $match)
		? array(idf_unescape($match[1]), idf_unescape($match[2]))
		: preg_split('~\s+AND\s+~i', trim($val))
	);
	// the values are quoted also if they are numbers, an unquoted number can't be compared with a text column
	return (count($range) == 2 ? q($range[0]) . " AND " . q($range[1]) : "NULL AND NULL");
}

/** Create SQL string from field type
* @param FieldType $field
*/
function process_type(array $field, string $collate = "COLLATE"): string {
	return " " . (is_user_type($field["type"]) ? idf_escape($field["type"]) : $field["type"])
		. process_length($field["length"])
		. (preg_match(number_type(), $field["type"]) && in_array($field["unsigned"], driver()->unsigned) ? " $field[unsigned]" : "")
		. (preg_match('~' . text_type() . '~', $field["type"]) && $field["collation"]
			? " $collate " . (JUSH == "mssql" && preg_match('~^\w+$~', $field["collation"]) ? $field["collation"] : q($field["collation"]))
			: ""
		)
	;
}

/** Create SQL string from field
* @param Field $field basic field information
* @param Field $type_field information about field type
* @return list<string> ["field", "type", "NULL", "DEFAULT", "ON UPDATE" or "SRID", "COMMENT", "AUTO_INCREMENT"]
*/
function process_field(array $field, array $type_field): array {
	return array(
		idf_escape(trim($field["field"])),
		process_type($type_field),
		($field["null"] ? " NULL" : " NOT NULL"), // NULL for timestamp
		default_value($field),
		// MySQL requires the same precision as the column
		(preg_match('~timestamp|datetime~', $field["type"]) && $field["on_update"] ? " ON UPDATE $field[on_update]" . process_length($field["length"])
			: (preg_match('~' . geometry_type() . '~', $field["type"]) && $field["srid"] != "" ? " SRID " . number($field["srid"])
			: "")),
		(support("comment") && $field["comment"] != "" ? " COMMENT " . q($field["comment"]) : ""),
		($field["auto_increment"] ? auto_increment() : null),
	);
}

/** Get default value clause
* @param Field $field
*/
function default_value(array $field): string {
	if ($field["default"] === null) {
		return "";
	}
	$default = str_replace("\r", "", $field["default"]);
	$generated = $field["generated"];
	$string = !preg_match('~]$~', $field["length"]) // a PostgreSQL array literal is quoted by starting with {, ARRAY[] is an expression
		&& (preg_match('~char|binary|text|clob|json|enum|set|String~', $field["type"]) || driver()->enumLength($field)); // String - ClickHouse
	// MySQL requires () around expressions except CURRENT_TIMESTAMP, literals like b'1' don't need them
	$parentheses = (JUSH == "sqlite" || (JUSH == "sql" && $field["default_sql"] && !preg_match("~^(current_timestamp(\\(\\d*\\))?|[bx]'[\\da-f]*')$~i", $default)));
	return (in_array($generated, driver()->generated)
		? (JUSH == "mssql" ? " AS ($default)" . ($generated == "VIRTUAL" ? "" : " $generated") : " GENERATED ALWAYS AS ($default) $generated")
		: (preg_match('~^GENERATED ~i', $default)
			? " $default"
			: " DEFAULT " . (!$field["default_sql"] && ($string || preg_match('~^(?![a-z])~i', $default))
				? (JUSH == "sql" && preg_match('~text|json~', $field["type"]) ? "(" . q($default) . ")" : q($default)) // MySQL requires () around default value of text column
				: ($parentheses ? "($default)" : $default)
			)
		)
	);
}

/** Print table interior for fields editing
* @param (Field|RoutineField)[] $fields
* @param list<string> $collations
* @param 'TABLE'|'PROCEDURE'|'FUNCTION' $type
* @param string[] $foreign_keys
*/
function edit_fields(array $fields, array $collations, $type = "TABLE", array $foreign_keys = array()): void {
	$fields = array_values($fields);
	$default_class = (($_POST ? $_POST["defaults"] : get_setting("defaults")) ? "" : " class='hidden'");
	$comment_class = (($_POST ? $_POST["comments"] : get_setting("comments")) ? "" : " class='hidden'");
	echo "<thead><tr>\n";
	echo ($type == "PROCEDURE" ? "<td>" : "");
	echo "<th id='label-name'>" . ($type == "TABLE" ? lang(136) : lang(137));
	echo "<th id='label-type'>" . lang(65) . "<textarea id='enum-edit' rows='4' cols='12' wrap='off' hidden></textarea>" . script("qs('#enum-edit').onblur = editingLengthBlur;");
	echo "<th id='label-length'>" . lang(138);
	echo "<th>" . lang(139); // no label required, options have their own label
	if ($type != "TABLE" && support("routine_default")) {
		echo "<th id='label-default'>" . lang(68);
	}
	if ($type == "TABLE") {
		echo "<th id='label-null'>NULL\n";
		echo "<th><input type='radio' name='auto_increment_col' value=''><abbr id='label-ai' title='" . lang(67) . "'>A_I</abbr>";
		echo doc_link(array(
			'sql' => "example-auto-increment.html",
			'mariadb' => "auto_increment/",
			'sqlite' => "autoinc.html",
			'pgsql' => "datatype-numeric.html#DATATYPE-SERIAL",
			'cockroach' => "serial",
			'mssql' => "t-sql/statements/create-table-transact-sql-identity-property",
		));
		echo "<th id='label-default'$default_class>" . lang(68);
		echo (support("comment") ? "<th id='label-comment'$comment_class>" . lang(66) : "");
	}
	$last_col = !support("move_col"); // the column can be added only to the end
	echo "<td>" . icon("plus", "add[" . ($last_col ? count($fields) : 0) . "]", "+", lang(140), ($last_col ? on('click', 'editingAddLastRow') : ""));
	echo "<tbody" . on('click', 'editingClick') . on('input', 'editingInput') . on('keydown', 'editingKeydown') . ">\n";
	foreach ($fields as $i => $field) {
		$i++;
		$orig = $field[($_POST ? "orig" : "field")];
		$display = (isset($_POST["add"][$i-1]) || (isset($field["field"]) && !idx($_POST["drop_col"], $i))) && (support("drop_col") || $orig == "");
		echo "<tr" . ($display ? "" : " hidden") . ">\n";
		echo ($type == "PROCEDURE" ? "<td>" . html_select("fields[$i][inout]", explode("|", driver()->inout), $field["inout"]) : "") . "<th>";
		echo (support("move_col") ? icon("move", "", "↕", lang(141)) . " " : "");
		if ($display) {
			echo "<input name='fields[$i][field]' value='" . h($field["field"]) . "' data-maxlength='64' autocapitalize='off' aria-labelledby='label-name'"
				. (isset($_POST["add"][$i-1]) ? " autofocus" : "") . ">";
		}
		echo input_hidden("fields[$i][orig]", $orig);
		edit_type("fields[$i]", $field, $collations, $foreign_keys);
		if ($type != "TABLE" && support("routine_default")) {
			echo "<td><input name='fields[$i][default]' value='" . h($field["default"]) . "' aria-labelledby='label-default'>";
		}
		if ($type == "TABLE") {
			echo (JUSH == "sql" && min_version(8, 99)
				? "<input type='number' name='fields[$i][srid]'" . option_types((string) $field["type"], geometry_type())
					. " value='" . h($field["srid"]) . "' min='0' placeholder='(SRID)' title='SRID'>"
				: ""
			);
			echo "<td><label class='block'>" . checkbox("fields[$i][null]", 1, $field["null"], "", "", "", "label-null") . "</label>";
			echo "<td><label class='block'><input type='radio' name='auto_increment_col' value='$i'" . ($field["auto_increment"] ? " checked" : "") . " aria-labelledby='label-ai'></label>";
			echo "<td$default_class>" . html_select("fields[$i][generated]", array_merge(array("", "DEFAULT", "DEFAULT SQL"), driver()->generated), $field["generated"], "", "label-default") . " ";
			$attrs = " name='fields[$i][default]' aria-labelledby='label-default'";
			$value = h($field["default"]);
			// \n to preserve the leading newline
			echo (preg_match('~\n~', $field["default"]) ? "<textarea$attrs rows='2' cols='30' style='vertical-align: bottom;'>\n$value</textarea>" : "<input$attrs value='$value'>");
			if (support("comment")) {
				$attrs = " name='fields[$i][comment]' data-maxlength='" . (min_version(5.5) ? 1024 : 255) . "' aria-labelledby='label-comment'";
				echo "<td$comment_class>" . adminer()->commentInput('COLUMN', $attrs, $field["comment"]);
			}
		}
		echo "<td>";
		echo (support("move_col") ? icon("plus", "add[$i]", "+", lang(140)) . " " : "");
		echo ($orig == "" || support("drop_col") ? icon("cross", "drop_col[$i]", "x", lang(142)) : "");
	}
}

/** Add or remove field
* @param Field[] $fields
* @param-out (Field|array{})[] $fields
*/
function process_fields(array &$fields): bool {
	if ($_POST["add"]) {
		$fields = array_values($fields);
		array_splice($fields, key($_POST["add"]), 0, array(array()));
	}
	return $_POST["add"] || $_POST["drop_col"];
}

/** Drop old object and create a new one
* @param string $drop drop old object query
* @param string $create create new object query
* @param string $drop_created drop new object query, used if DDL is not transactional
* @param string $test create test object query, used if DDL is not transactional
* @param string $drop_test drop test object query, used if DDL is not transactional
* @return void redirect on success
*/
function drop_create(
	string $drop,
	string $create,
	string $drop_created,
	string $test,
	string $drop_test,
	string $location,
	string $message_drop,
	string $message_alter,
	string $message_create,
	string $old_name,
	string $new_name
): void {
	if ($_POST["drop"]) {
		query_redirect($drop, $location, $message_drop);
	} elseif ($old_name == "") {
		query_redirect($create, $location, $message_create);
	} elseif (support("transaction_ddl")) {
		driver()->begin();
		queries_redirect($location, $message_alter, queries($drop) && queries($create) && driver()->commit());
		driver()->rollback(); // after queries_redirect() to not overwrite error
	} elseif ($old_name != $new_name) {
		$created = queries($create);
		queries_redirect($location, $message_alter, $created && queries($drop));
		if ($created && $drop_created) { // the name of the new object may be generated by the server
			queries($drop_created);
		}
	} else {
		queries_redirect(
			$location,
			$message_alter,
			queries($test) && queries($drop_test) && queries($drop) && queries($create)
		);
	}
}

/** Generate SQL query for creating trigger
* @param Trigger $row
*/
function create_trigger(string $on, array $row): string {
	$timing_event = " $row[Timing] $row[Event]" . (preg_match('~ OF~', $row["Event"]) ? " $row[Of]" : ""); // SQL injection
	return "CREATE TRIGGER "
		. idf_escape($row["Trigger"])
		. (JUSH == "mssql" ? $on . $timing_event : $timing_event . $on)
		. preg_replace('~[\s;]+$~', '', " $row[Type]\n$row[Statement]")
		. ";"
	;
}

/** Quote string by dollar quoting which doesn't escape anything, e.g. $$string$$ */
function q_dollar(string $string): string {
	$delimiter = '$$';
	while (strpos($string . $delimiter, $delimiter) != strlen($string)) { // the delimiter must not be inside the string nor overlap its end
		$delimiter = '$_' . substr($delimiter, 1);
	}
	return $delimiter . $string . $delimiter;
}

/** Get the SQL keywords preceding the collation of a routine parameter */
function routine_collate(?string $collation): string {
	static $charsets = array();
	if ($collation && !$charsets) {
		foreach (collations() as $charset => $vals) {
			// MariaDB collations usable with all charsets are grouped under an empty charset
			foreach ((array) $vals as $val) {
				$charsets[$val] = $charset;
			}
		}
	}
	// MySQL doesn't accept COLLATE alone in a routine parameter
	return ($charsets[$collation] ? "CHARACTER SET " . q($charsets[$collation]) . " " : "") . "COLLATE";
}

/** Generate SQL query for creating routine
* @param 'PROCEDURE'|'FUNCTION' $routine
* @param Routine $row
*/
function create_routine($routine, array $row): string {
	$set = array();
	$fields = $row["fields"];
	ksort($fields); // enforce fields order
	foreach ($fields as $field) {
		if ($field["field"] != "") {
			$inout = (preg_match("~^(" . driver()->inout . ")\$~", $field["inout"]) ? $field["inout"] : "");
			$default = (support("routine_default") && $field["default"] != "" ? (JUSH == "mssql" ? " = " : " DEFAULT ") . $field["default"] : ""); // an SQL expression
			// T-SQL prefixes the parameters by @ which can't be escaped (SQL injection), it puts OUTPUT after the type and accepts no COLLATE
			$set[] = "\n  " . (JUSH == "mssql"
				? "@$field[field]" . process_type($field) . $default . ($inout ? " $inout" : "")
				: ($inout ? "$inout " : "") . idf_escape($field["field"]) . process_type($field, routine_collate($field["collation"])) . $default
			);
		}
	}
	$definer = "";
	$options = array();
	foreach (routine_options($routine) as $key => $values) {
		$value = idx($row["options"], $key, "");
		if ($key == "DEFINER") { // DEFINER precedes the routine type, it is not a characteristic
			$definer = ($value ? " $key=" . implode("@", array_map('Adminer\q', explode("@", $value, 2))) : "");
		} elseif (!$values) {
			if ($value != "") {
				$options[] = "$key " . q($value);
			}
		} elseif ($value != reset($values) && in_array($value, $values)) { // print only the non-default characteristics, the value must be verified because it's not escaped
			$options[] = $value;
		}
	}
	$language = $row["language"];
	$definition = preg_replace('~[\s;]+$~', '', $row["definition"]);
	$dollar_quote = (JUSH == "pgsql" || ($language && $language != "sql")); // PostgreSQL quotes the body in all languages, MySQL only in the external ones
	$parameters = ($set ? implode(",", $set) . "\n" : "");
	return "CREATE$definer $routine "
		. table(trim($row["name"]))
		// T-SQL doesn't accept empty parentheses in a procedure, a function requires them even if it has no parameter
		. (JUSH == "mssql" && $routine == "PROCEDURE" ? rtrim($parameters) : " ($parameters)")
		. ($routine == "FUNCTION" ? "\nRETURNS" . process_type($row["returns"], routine_collate($row["returns"]["collation"])) : "")
		. ($language ? " LANGUAGE $language" : "")
		. ($options ? "\n" . implode(" ", $options) : "")
		. ($dollar_quote ? " AS " . q_dollar("\n" . trim($definition) . "\n") : (JUSH == "mssql" ? "\nAS" : "") . "\n$definition;")
	;
}

/** Remove the definer of the logged user from a CREATE command */
function remove_definer(string $query): string {
	$definer = implode("@", array_map('Adminer\idf_escape', explode("@", logged_user(), 2))); // the same rule as in routine(), the definer of another account must be preserved
	return preg_replace('(^([A-Z =]+) DEFINER=' . preg_quote($definer) . ')', '\1', $query);
}

/** Get the name of a new object by Adminer::namePattern()
* @param 'PRIMARY'|'UNIQUE'|'INDEX'|'FULLTEXT'|'SPATIAL'|'VECTOR'|'FOREIGN'|'CHECK'|'TRIGGER' $type
* @param list<string> $columns
*/
function object_name(string $type, string $table, array $columns): string {
	return str_replace(array("{table}", "{columns}"), array($table, implode("_", $columns)), adminer()->namePattern($type));
}

/** Format foreign key to use in SQL query
* @param ForeignKey $foreign_key
* @param string $name empty to let the database choose it
*/
function format_foreign_key(array $foreign_key, string $name = ""): string {
	$db = $foreign_key["db"];
	$ns = $foreign_key["ns"];
	return ($name != "" ? " CONSTRAINT " . idf_escape($name) : "") . " FOREIGN KEY (" . implode(", ", array_map('Adminer\idf_escape', $foreign_key["source"])) . ") REFERENCES "
		. ($db != "" && $db != $_GET["db"] ? idf_escape($db) . "." : "")
		. ($ns != "" && $ns != $_GET["ns"] ? idf_escape($ns) . "." : "")
		. idf_escape($foreign_key["table"])
		. " (" . implode(", ", array_map('Adminer\idf_escape', $foreign_key["target"])) . ")" //! reuse $name - check in older MySQL versions
		. (preg_match("~^(" . driver()->onActions . ")\$~", $foreign_key["on_delete"]) ? " ON DELETE $foreign_key[on_delete]" : "")
		. (preg_match("~^(" . driver()->onActions . ")\$~", $foreign_key["on_update"]) ? " ON UPDATE $foreign_key[on_update]" : "")
		. ($foreign_key["deferrable"] ? " $foreign_key[deferrable]" : "")
	;
}

/** Add a file to TAR
* @param TmpFile $tmp_file
* @return void prints the output
*/
function tar_file(string $filename, $tmp_file): void {
	$return = pack("a100a8a8a8a12a12", $filename, 644, 0, 0, decoct($tmp_file->size), decoct(time()));
	$checksum = 8*32; // space for checksum itself
	for ($i=0; $i < strlen($return); $i++) {
		$checksum += ord($return[$i]);
	}
	$return .= sprintf("%06o\0 ", $checksum);
	echo $return;
	echo str_repeat("\0", 512 - strlen($return));
	$tmp_file->send();
	echo str_repeat("\0", 511 - ($tmp_file->size + 511) % 512);
}

/** Get the version of the database system as used in its documentation URLs */
function doc_version(): string {
	$server_info = connection()->server_info;
	if (JUSH == 'oracle') {
		// the version is the major number of e.g. "Oracle Database 19c ... Version 19.3.0.0.0", PDO reports the version alone
		// Oracle names the releases by the year since 18 and publishes only those under it; 12.2 and older have a layout of their own, so they get the oldest documentation JUSH links
		preg_match('~(?:.* |^)(\d+)\.\d+\.\d+\.\d+\.\d+~s', $server_info, $match);
		return ($match[1] >= 18 ? $match[1] : "19");
	}
	// MySQL uses calendar versioning since 26.7 so the URL needs both the year and the month the two most significant digits give the documented version of PostgreSQL (18, 9.6) and MS SQL (16)
	// CockroachDB also documents each year and month (v25.4)
	$regexp = (JUSH == 'sql' || connection()->flavor == 'cockroach' ? '~^\d+\.\d+~' : '~^\d\.?\d~');
	$version = (preg_match($regexp, $server_info, $match) ? $match[0] : "");
	if (JUSH == 'mssql') {
		// MS SQL identifies the versions by monikers: https://learn.microsoft.com/en-us/sql/sql-server/versioning-system-monikers-ui-sql-server
		// Azure SQL Database reports the version of SQL Server 2014 which is not documented anymore, SQL Server 2017 is the oldest documented version
		//! SERVERPROPERTY('EngineEdition') would distinguish Managed Instance (azuresqldb-mi-current), Synapse (azure-sqldw-latest) and Fabric (fabric-sqldb) but it costs an extra query
		return ($version >= 15 ? "sql-server-ver$version" : ($version == 12 ? "azuresqldb-current" : "sql-server-2017"));
	}
	return $version;
}

/** Create link to database documentation
* @param string[] $paths JUSH => $path
* @param string $text HTML code (🕮 is not on Mac)
* @return string HTML code
*/
function doc_link(array $paths, string $text = "📖"): string {
	$version = doc_version();
	$urls = array(
		'sql' => "https://dev.mysql.com/doc/refman/$version/en/",
		'sqlite' => "https://www.sqlite.org/",
		'pgsql' => "https://www.postgresql.org/docs/" . (connection()->flavor == 'cockroach' ? "current" : $version) . "/",
		'mssql' => "https://learn.microsoft.com/en-us/sql/",
		'oracle' => "https://docs.oracle.com/en/database/oracle/oracle-database/$version/",
	);
	if (connection()->flavor == 'maria') {
		$urls['sql'] = "https://mariadb.com/kb/en/";
		$paths['sql'] = ($paths['mariadb'] ?: str_replace(".html", "/", $paths['sql']));
	}
	if (connection()->flavor == 'cockroach' && $paths['cockroach']) { // the others link the PostgreSQL documentation
		$urls['pgsql'] = "https://docs.cockroachlabs.com/docs/v$version/";
		$paths['pgsql'] = $paths['cockroach'];
	}
	return ($paths[JUSH]
		? " <a href='" . h($urls[JUSH] . $paths[JUSH] . (JUSH == 'mssql' ? "?view=$version" : "")) . "'" . target_blank() . " class='doc' title='" . lang(143) . "'>$text</a>"
		: ""
	);
}

/** Compute size of database
* @return string formatted
*/
function db_size(string $db): string {
	if (!connection()->select_db($db)) {
		return "?";
	}
	$return = 0;
	foreach (table_status() as $table_status) {
		$return += $table_status["Data_length"] + $table_status["Index_length"];
	}
	return adminer()->formatSizeValue($return);
}

/** Print SET NAMES if utf8mb4 might be needed */
function set_utf8mb4(string $create): void {
	static $set = false;
	if (!$set && preg_match('~\butf8mb4~i', $create)) { // possible false positive
		$set = true;
		echo "SET NAMES " . charset(connection()) . ";\n\n";
	}
}

?>
<?php
if (DB == "" && isset($_GET["ns"])) {	// menu form for changing DB preserves ns which leads to this combination
	redirect(remove_from_uri('ns'), null, 301);
}

if (
	!(DB != ""
		? connection()->select_db(DB)
		: isset($_GET["sql"]) || isset($_GET["dump"]) || isset($_GET["database"]) || isset($_GET["processlist"]) || isset($_GET["privileges"]) || isset($_GET["user"]) || isset($_GET["variables"])
			|| $_GET["script"] == "connect"
	)
) {
	if (DB != "" || $_GET["refresh"]) {
		restart_session();
		set_session("dbs", null);
	}
	if (DB != "") {
		page_header(lang(17) . ": " . h(DB), adminer()->error(), true, "", "db");
	} else {
		if (!isset($_GET["db"]) && support("single_db")) { // there is nothing to choose from, take the user to the only database
			$databases = adminer()->databases();
			if ($databases) {
				redirect(ME . "db=" . url_escape($databases[0]));
			}
		}

		if ($_POST["db"] && !$error) {
			queries_redirect(substr(ME, 0, -1), lang(144), drop_databases($_POST["db"]));
		}

		page_header(lang(145), $error, false);
		echo "<p class='links'>\n";
		foreach (
			array(
				'database' => lang(146),
				'privileges' => lang(86),
				'processlist' => lang(95),
				'variables' => lang(96),
				'status' => lang(97),
			) as $key => $val
		) {
			if (support($key)) {
				echo "<a href='" . h(ME) . "$key='>$val</a>\n";
			}
		}
		echo "<p>" . lang(147, get_driver(DRIVER), "<b>" . h(connection()->server_info) . "</b>", "<b>" . connection()->extension . "</b>") . "\n";
		echo "<p>" . lang(148, "<b>" . h(logged_user()) . "</b>") . "\n";

		$databases = adminer()->databases();
		$filter = $_GET["filter"]; // sent by the Ctrl+K box without JavaScript
		if ($filter != "") {
			foreach ($databases as $key => $db) {
				if (stripos($db, $filter) === false) {
					unset($databases[$key]);
				}
			}
		}
		if ($databases) {
			$scheme = support("scheme");
			echo "<form method='post'>\n";
			echo "<table class='checkable odds'" . on('click', 'tableClick') . on('dblclick', 'tableClick') . ">\n";
			echo "<thead><tr>"
				. (support("database") ? "<td class='hover'>" : "")
				// the databases are sorted by name, except in MS SQL which doesn't order them at all
				. "<th" . (JUSH != 'mssql' ? " aria-sort='ascending'" : "") . ">" . lang(17)
				. (get_session("dbs") !== null ? " - <a href='" . h(ME) . "refresh=1'>" . lang(149) . "</a>" : "")
				. "<th>" . lang(150)
				. "<th>" . lang(151)
				. "<th>" . lang(152) . " - <a href='" . h(ME) . "dbsize=1'" . on('click', 'ajaxSetHtml', ME . "script=connect") . ">" . lang(153) . "</a>"
				. "<tbody>\n"
			;

			$databases = ($_GET["dbsize"] ? count_tables($databases) : array_flip($databases));
			$i = 0;
			foreach ($databases as $db => $tables) {
				$root = h(preg_replace('~&db=[^&]*~', '', ME)) . "db=" . url_escape($db); // ME contains an empty db= if the user got here from the only database
				$id = "db-" . ($i++);
				echo "<tr>" . (support("database") ? "<td class='hover'>" . checkbox("db[]", $db, in_array($db, (array) $_POST["db"]), "", "", "", $id) : "");
				echo "<th><a href='$root' id='$id'>" . h($db) . "</a>";
				$collation = h(db_collation($db, array()));
				echo "<td>" . (support("database") ? "<a href='$root" . ($scheme ? "&amp;ns=" : "") . "&amp;database=' title='" . lang(82) . "'>$collation</a>" : $collation);
				echo "<td align='right'><a href='$root&amp;schema=' id='tables-" . h($db) . "' title='" . lang(85) . "'>" . ($_GET["dbsize"] ? format_number($tables) : "?") . "</a>";
				echo "<td align='right' id='size-" . h($db) . "'>" . ($_GET["dbsize"] ? db_size($db) : "?");
				echo "\n";
			}

			echo "</table>\n";
			echo (support("database")
				? "<div class='footer'><div>\n"
					. "<fieldset><legend>" . lang(154) . " <span id='selected'></span></legend><div>\n"
					. "<input type='hidden' name='all' value=''" . on('click', 'countDbs') . ">\n" // used by trCheck()
					. "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm() . ">\n"
					. "</div></fieldset>\n"
					. "</div></div>\n"
				: ""
			);
			echo input_token();
			echo "</form>\n";
			echo script("tableCheck();");
		}

		$adminer = adminer();
		$plugins = ($adminer instanceof Plugins ? $adminer->plugins : array());
		$drivers = ($adminer instanceof Plugins ? $adminer->drivers : array());
		$designs = design_checksums();
		if ($plugins || $drivers || $designs) {
			$checksums = ($adminer instanceof Plugins ? $adminer->checksums() : array());
			$official = Plugins::officialChecksums();

			$update_link = function (string $url): string {
				return " (<a href='$url'" . target_blank() . " class='update'>" . VERSION . "</a>)";
			};

			$plugin_version = function (string $file) use ($checksums, $official, $update_link): string {
				return ($checksums[$file] && $official[$file] && $checksums[$file] !== $official[$file] // unknown plugins are never reported; !== because e.g. '1e5' == '100000'
					? $update_link("https://www.adminer.org/plugins/?version=" . VERSION)
					: ""
				);
			};

			echo "<div class='plugins'>\n";
			echo "<h3>" . lang(156) . "</h3>\n<ul>\n";
			foreach ($plugins as $plugin) {
				$reflection = new \ReflectionObject($plugin);
				$description = Plugins::describe($plugin);
				echo "<li><b>" . h(Plugins::pluginName($plugin)) . "</b>" . ($description != "" ? ": $description" : "")
					. $plugin_version(basename((string) $reflection->getFileName(), '.php'))
					. "\n"
				;
			}
			foreach ($drivers as $id => $name) {
				echo "<li><b>" . h($id) . "</b>: " . h($name) . $plugin_version(basename((string) $adminer->driverFiles[$id], '.php')) . "\n";
			}
			if ($designs) {
				$official_designs = official_design_checksums();
				foreach ($designs as $filename => $design) {
					list($name, $checksum) = $design;
					$official_design = $official_designs["$name/$filename"];
					echo "<li><b>" . h($filename) . "</b>" . h($name ? ": $name" : "")
						. ($official_design && $official_design !== $checksum ? $update_link("https://www.adminer.org/?version=" . VERSION . "#extras") : "") // unknown designs are never reported
						. "\n"
					;
				}
			}
			echo "</ul>\n";
			adminer()->pluginsLinks();
			echo "</div>\n";
		}
	}

	page_footer("db");
	exit;
}

if (support("scheme")) {
	if (DB != "" && $_GET["ns"] !== "") {
		if (!isset($_GET["ns"])) { // when the user goes to a database, take him to the default schema
			redirect(preg_replace('~&db=[^&]+~', '\0&ns=' . url_escape(get_schema()), relative_uri()));
		}
		if (!set_schema($_GET["ns"])) {
			page_header(lang(16) . h(": $_GET[ns]"), adminer()->error(), true, "", "ns");
		}
	}
}


adminer()->afterConnect();

?>
<?php
class TmpFile {
	/** @var resource */ private $handler;
	/** @visibility protected(set) */ public int $size = 0;

	function __construct() {
		$this->handler = tmpfile();
	}

	function write(string $contents): void {
		$this->size += strlen($contents);
		fwrite($this->handler, $contents);
	}

	function send(): void {
		fseek($this->handler, 0);
		fpassthru($this->handler);
		fclose($this->handler);
	}
}


if ($_GET["select"] != "" && ($_POST["edit"] || $_POST["clone"]) && !$_POST["save"]) {
	$_GET["edit"] = $_GET["select"];
}
// this is matched by compile.php
if (isset($_GET["callf"])) {
	$_GET["call"] = $_GET["callf"];
}
if (isset($_GET["function"])) {
	$_GET["procedure"] = $_GET["function"];
}

if (isset($_GET["download"])) {
	?>
<?php
$TABLE = $_GET["download"];
$fields = fields($TABLE);
header("Content-Type: application/octet-stream");
$values = array_merge((array) $_GET["where"], (array) $_GET["val"]); // val[] holds the values of the conditions with a function
header("Content-Disposition: attachment; filename=" . friendly_url("$TABLE-" . implode("_", $values)) . "." . friendly_url($_GET["field"]));
$select = array(idf_escape($_GET["field"]));
$result = driver()->select($TABLE, $select, array(where($_GET, $fields)), $select);
$row = ($result ? $result->fetch_row() : array());
echo driver()->value($row[0], $fields[$_GET["field"]]);
exit; // don't output footer

} elseif (isset($_GET["table"])) {
	?>
<?php
$TABLE = $_GET["table"];
$fields = fields($TABLE);
if (!$fields) {
	$error = adminer()->error();
}
$table_status = table_status1($TABLE);
$name = adminer()->tableName($table_status);
$error = $error ?: h($table_status["Error"]); // the servers return an error instead of the comment of a table which cannot be opened

page_header(
	($fields && is_view($table_status) ? $table_status['Engine'] == 'materialized view' ? lang(157) : lang(158) : lang(159)) . ": " . ($name != "" ? $name : h($TABLE)),
	$error,
	array(),
	"",
	(!$fields && driver()->primary == ""), // an empty table has no fields in the drivers without a schema
	($fields ? doc_link(array(JUSH => driver()->tableHelp($TABLE, is_view($table_status)))) : "")
);

$rights = array();
foreach ($fields as $key => $field) {
	$rights += $field["privileges"];
}
adminer()->selectLinks($table_status, (isset($rights["insert"]) || !support("table") ? "" : null));

$comment = $table_status["Comment"];
if ($comment != "") {
	echo "<p class='nowrap'>" . lang(66) . ": " . adminer()->commentValue('TABLE', $comment) . "\n";
}

if ($fields) {
	adminer()->tableStructurePrint($fields, $table_status);
}

/** Print links to tables
* @param list<array{table: string, ns: string}> $tables
*/
function tables_links(array $tables): void {
	echo "<ul>\n";
	foreach ($tables as $row) {
		$link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($row["ns"]), ME);
		echo "<li><a href='" . h($link . "table=" . url_escape($row["table"])) . "'>" . ($row["ns"] != $_GET["ns"] ? "<b>" . h($row["ns"]) . "</b>." : "") . h($row["table"]) . "</a>";
	}
	echo "</ul>\n";
}

$inherits = driver()->inheritsFrom($TABLE);
if ($inherits) {
	echo "<h3>" . lang(160) . "</h3>\n";
	tables_links($inherits);
}

if (support("indexes") && driver()->supportsIndex($table_status)) {
	echo "<div>\n";
	echo "<h3 id='indexes'>" . lang(161) . "</h3>\n";
	$indexes = indexes($TABLE);
	if ($indexes) {
		adminer()->tableIndexesPrint($indexes, $table_status);
	}
	if (driver()->supportsAlterIndex($table_status)) {
		echo '<p class="links hover"><a href="' . h(ME) . 'indexes=' . url_escape($TABLE) . '">' . lang(162) . "</a>\n";
	}
	echo "</div>\n";
}

if (!is_view($table_status) && driver()->supportsAlterTable($table_status)) {
	if (fk_support($table_status)) {
		echo "<div>\n";
		echo "<h3 id='foreign-keys'>" . lang(132) . "</h3>\n";
		$foreign_keys = foreign_keys($TABLE);
		$alterable = function_exists('Adminer\alter_table'); // IGDB only reads foreign keys
		if ($foreign_keys) {
			echo "<table>\n";
			echo "<thead><tr><th>" . lang(163) . "<th>" . lang(164) . "<th>" . lang(135) . "<th>" . lang(134) . ($alterable ? "<td class='hover'>" : "") . "<tbody>\n";
			$i = 0;
			foreach ($foreign_keys as $name => $foreign_key) {
				$id = "fk-" . ($i++);
				echo "<tr" . (!is_int($name) ? " title='" . h($name) . "'" : "") . ">"; // SQLite and IGDB identify foreign keys by their position
				echo "<th id='$id'><i>" . implode("</i>, <i>", array_map('Adminer\h', $foreign_key["source"])) . "</i>";
				$link = ($foreign_key["db"] != ""
					? preg_replace('~&db=[^&]*~', "&db=" . url_escape($foreign_key["db"]), ME)
					: ($foreign_key["ns"] != "" ? preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($foreign_key["ns"]), ME) : ME)
				);
				echo "<td><a href='" . h($link . "table=" . url_escape($foreign_key["table"])) . "'>"
					. ($foreign_key["db"] != "" && $foreign_key["db"] != DB ? "<b>" . h($foreign_key["db"]) . "</b>." : "")
					. ($foreign_key["ns"] != "" && $foreign_key["ns"] != $_GET["ns"] ? "<b>" . h($foreign_key["ns"]) . "</b>." : "")
					. h($foreign_key["table"])
					. "</a>"
				;
				echo "(<i>" . implode("</i>, <i>", array_map('Adminer\h', $foreign_key["target"])) . "</i>)";
				echo "<td>" . h($foreign_key["on_delete"]);
				echo "<td>" . h($foreign_key["on_update"]);
				echo ($alterable
					? '<td class="hover"><a href="' . h(ME . 'foreign=' . url_escape($TABLE) . '&name=' . url_escape($name)) . '"'
						. " id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . '</a>'
					: ''
				);
				echo "\n";
			}
			echo "</table>\n";
		}
		echo ($alterable ? '<p class="links hover"><a href="' . h(ME) . 'foreign=' . url_escape($TABLE) . '">' . lang(166) . "</a>\n" : '');
		echo "</div>\n";
	}

	if (support("check")) {
		echo "<div>\n";
		echo "<h3 id='checks'>" . lang(167) . "</h3>\n";
		$check_constraints = driver()->checkConstraints($TABLE);
		if ($check_constraints) {
			echo "<table>\n";
			$i = 0;
			foreach ($check_constraints as $key => $val) {
				$id = "check-" . ($i++);
				echo "<tr" . ($key != $val ? " title='" . h($key) . "'" : "") . ">"; // SQLite identifies unnamed checks by their clause
				echo "<td id='$id'><code class='sql jush-" . JUSH . "'>" . shorten_utf8(preg_replace('~\s+~', ' ', ltrim($val)), 80, "</code>");
				echo "<td class='hover'><a href='" . h(ME . 'check=' . url_escape($TABLE) . '&name=' . url_escape($key)) . "' id='$id-alter' aria-labelledby='$id-alter $id'>"
					. lang(165) . "</a>";
				echo "\n";
			}
			echo "</table>\n";
		}
		echo '<p class="links hover"><a href="' . h(ME) . 'check=' . url_escape($TABLE) . '">' . lang(168) . "</a>\n";
		echo "</div>\n";
	}
}

if (support(is_view($table_status) ? "view_trigger" : "trigger") && driver()->supportsAlterTable($table_status)) {
	echo "<div>\n";
	echo "<h3 id='triggers'>" . lang(169) . "</h3>\n";
	$triggers = triggers($TABLE);
	if ($triggers) {
		echo "<table>\n";
		$i = 0;
		foreach ($triggers as $key => $val) {
			$id = "trigger-" . ($i++);
			echo "<tr valign='top'><td>" . h($val[0]) . "<td>" . h($val[1]) . "<th id='$id'>" . h($key)
				. "<td class='hover'><a href='" . h(ME . 'trigger=' . url_escape($TABLE) . '&name=' . url_escape($key)) . "' id='$id-alter' aria-labelledby='$id-alter $id'>"
				. lang(165) . "</a>";
			$routine = $val[2];
			if ($routine) { // PostgreSQL triggers only call a function which is what users usually want to alter
				$routine_link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($routine["ns"]), ME) . 'function=' . url_escape($routine["function"]) . '&name=' . url_escape($routine["name"]);
				echo ", <a href='" . h($routine_link) . "' title='" . h($routine["name"]) . "' id='$id-function' aria-labelledby='$id-function $id'>" . lang(170) . "</a>";
			}
			echo "\n";
		}
		echo "</table>\n";
	}
	echo '<p class="links hover"><a href="' . h(ME) . 'trigger=' . url_escape($TABLE) . '">' . lang(171) . "</a>\n";
	echo "</div>\n";
}

$shadow = driver()->shadowTables($TABLE);
if ($shadow) {
	echo "<h3 id='shadow-tables'>" . lang(172) . "</h3>\n";
	tables_links($shadow);
}

$inherited = driver()->inheritedTables($TABLE);
if ($inherited) {
	echo "<h3 id='partitions'>" . lang(173) . "</h3>\n";
	$partition = driver()->partitionsInfo($TABLE);
	if ($partition) {
		echo "<p><code class='sql jush-" . JUSH . "'>BY " . h("$partition[partition_by]($partition[partition])") . "</code>\n";
	}
	tables_links($inherited);
}

} elseif (isset($_GET["schema"])) {
	?>
<?php
page_header(lang(85), "", array(), h(DB . ($_GET["ns"] ? ".$_GET[ns]" : "")));

/** Get the column of a table, the referenced tables are placed right of the tables referencing them
* @param array<string, mixed[]> $referenced target table => referencing tables
* @param int[] $columns table => column, the computed columns are added to it
*/
function schema_column(string $table, array $referenced, array &$columns): int {
	if (!isset($columns[$table])) {
		$columns[$table] = 0; // stops the recursion in reference cycles
		foreach ((array) idx($referenced, $table) as $name => $refs) {
			if ($name != $table) { // a self-reference doesn't move the table
				$columns[$table] = max($columns[$table], schema_column($name, $referenced, $columns) + 1);
			}
		}
	}
	return $columns[$table];
}

/** Get type class to use in CSS
* @return string|void class=''
*/
function type_class(string $type) {
	foreach (
		array(
			'char' => 'text',
			'date' => 'time|year',
			'binary' => 'blob',
			'enum' => 'set',
		) as $key => $val
	) {
		if (preg_match("~$key|$val~", $type)) {
			return " class='$key'";
		}
	}
}

/** @var array{float, float}[] */
$table_pos = array();
$table_pos_js = array();
$table_pos_default = array();
/** @var float[][] */
$field_pos = array(); // table => field => position
$SCHEMA = ($_GET["schema"] ?: $_COOKIE["adminer_schema-" . str_replace(".", "_", DB)]); // $_COOKIE["adminer_schema"] was used before 3.2.0 //! ':' in table name
preg_match_all('~([^:]+):([-0-9.]+)x([-0-9.]+)(_|$)~', $SCHEMA, $matches, PREG_SET_ORDER);
foreach ($matches as $i => $match) {
	$table_pos[$match[1]] = array((float) $match[2], (float) $match[3]);
	$table_pos_js[] = "\n\t'" . js_escape($match[1]) . "': [ $match[2], $match[3] ]";
}

/** @var array{fields:Field[], pos:array{float, float}, references:string[][][]}[] */
$schema = array(); // table => array("fields" => array(name => field), "pos" => array(top, left), "references" => array(table => array(left => array(source, target))))
$referenced = array(); // target_table => array(table => array(left => target_column))
/** @var array<string, mixed[][]> */
$foreign_keys = array(); // table => foreign keys
$all_fields = driver()->allFields();
/** @var bool[] */
$hidden = array(); // tables hidden by a plugin, their references are not displayed either
$table_statuses = array();
foreach (table_status('', true) as $table => $table_status) {
	if (!is_view($table_status)) {
		if (adminer()->tableName($table_status) != "" && !$table_status["dependent"]) {
			$table_statuses[$table] = $table_status;
		} else {
			$hidden[$table] = true;
		}
	}
}
foreach ($table_statuses as $table => $table_status) {
	$pos = 0;
	$schema[$table]["fields"] = array();
	foreach ($all_fields[$table] as $field) {
		$pos += 1.25;
		$field_pos[$table][$field["field"]] = $pos;
		$schema[$table]["fields"][$field["field"]] = $field;
	}
	foreach (adminer()->foreignKeys($table) as $val) {
		// the target must be displayed too, otherwise the reference would be drawn as a line ending in nothing
		if ($val["db"] == "" && $val["ns"] == "" && !$hidden[$val["table"]]) {
			$foreign_keys[$table][] = $val;
			$referenced[$val["table"]][$table] = array(); // the lefts are computed after the layout
		}
	}
}

// arrange the tables in a grid, the columns are given by the foreign keys
/** @var int[] */
$columns = array(); // table => column
$grid = array(); // column => tables
/** @var float[] */
$widths = array(); // column => width in em
/** @var int[] */
$gutters = array(); // column => number of reference lines left of the column
foreach (array_keys($schema) as $name) {
	schema_column($name, $referenced, $columns);
}
arsort($columns); // process the rightmost tables first, their columns are final when the tables referencing them are moved
foreach ($columns as $name => $column) {
	// move the table as far right as its references allow, a reference spanning several columns would be drawn over the tables in between
	$min = null;
	foreach ((array) idx($foreign_keys, $name) as $val) {
		if ($val["table"] != $name && $schema[$val["table"]]) {
			$min = ($min === null ? $columns[$val["table"]] : min($min, $columns[$val["table"]]));
		}
	}
	$columns[$name] = max($column, (int) $min - 1);
}
/** @var float[] */
$table_width = array(); // table => width
foreach ($schema as $name => $table) {
	$column = $columns[$name];
	$grid[$column][] = $name;
	$text_width = .75 * strlen($name); // the table name is bold so its characters are wider than the columns
	foreach ($table["fields"] as $field) {
		$text_width = max($text_width, .65 * strlen($field["field"]));
	}
	// strlen() overestimates multi-byte names on purpose, a too narrow table would be overlapped by the reference lines
	$table_width[$name] = ceil($text_width) + 1; // whole em keeps the computed positions free of rounding errors
	$widths[$column] = max(idx($widths, $column, 0), $table_width[$name]);
}
foreach ($foreign_keys as $name => $vals) {
	foreach ($vals as $val) {
		// the line is drawn right of the referencing table, or left of it if the referenced table is not in a column to the right
		$gutter = $columns[$name] + (idx($columns, $val["table"], $columns[$name]) > $columns[$name] ? 1 : 0);
		$gutters[$gutter] = idx($gutters, $gutter, 0) + 1;
	}
}
ksort($grid);

$height = 0;
$width = 0;
$column_left = 0;
$prev_column = null;
/** @var float[] */
$table_left = array(); // table => left
foreach ($grid as $column => $tables) {
	if ($prev_column !== null) {
		// 1 em for the reference line, .7 em of space, round() to not print the rounding errors of .1
		$column_left = round($column_left + $widths[$prev_column] + 1.7 + idx($gutters, $column, 0) * .1, 1);
		// order the tables by the average position of the tables they are connected to
		$order = array();
		foreach ($tables as $name) {
			$sum = 0;
			$count = 0;
			$neighbors = array_keys((array) idx($referenced, $name));
			foreach ((array) idx($foreign_keys, $name) as $val) {
				$neighbors[] = $val["table"]; // array_column() is available since PHP 5.5
			}
			foreach ($neighbors as $name2) {
				if ($schema[$name2] && $columns[$name2] < $column) {
					$sum += $schema[$name2]["pos"][0];
					$count++;
				}
			}
			$order[$name] = ($count ? $sum / $count : $height); // tables without a placed neighbor go to the bottom
		}
		asort($order);
		$tables = array_keys($order);
	}
	$top = 0;
	foreach ($tables as $name) {
		$pos = 1.25 * count($schema[$name]["fields"]);
		$schema[$name]["pos"] = ($table_pos[$name] ?: array($top, $column_left)); // the saved position wins but the table still occupies its slot
		$table_left[$name] = $schema[$name]["pos"][1];
		$top += 2.5 + $pos;
		$height = max($height, $schema[$name]["pos"][0] + 2.5 + $pos);
		$width = max($width, round($schema[$name]["pos"][1] + $widths[$column], 1));
		if (!$table_pos[$name]) {
			$table_pos_default[] = "\n\t'" . js_escape($name) . "': [ " . $schema[$name]["pos"][0] . ", " . $schema[$name]["pos"][1] . " ]";
		}
	}
	$prev_column = $column;
}

// draw the reference lines 1 em right of the referencing table, the referenced table connects to them by its left edge
/** @var array<numeric-string, bool> */
$lefts = array();
$base_lefts = array();
foreach ($foreign_keys as $name => $vals) {
	foreach ($vals as $val) {
		$target_left = idx($table_left, $val["table"], $table_left[$name]);
		$source_right = $table_left[$name] + $widths[$columns[$name]]; // right of the whole column, a line right of a narrower table would cross the wider ones
		$right = ($target_left - 1 > $source_right); // a self-reference or a dragged table can put the referenced table elsewhere, then draw the line left of both, as before 6.0.1
		$left = ($right ? $source_right + 1 : min($table_left[$name], $target_left) - 1);
		$base = idx($base_lefts, (string) $left, 0);
		$base_lefts[(string) $left] = $base + 1;
		$left = round($right ? min($left + $base * .1, $target_left - 1) : $left - $base * .1, 1);
		while ($lefts[(string) $left]) {
			// find free $left
			$left -= .0001;
		}
		$schema[$name]["references"][$val["table"]][(string) $left] = array($val["source"], $val["target"]);
		$referenced[$val["table"]][$name][(string) $left] = $val["target"];
		$lefts[(string) $left] = true;
	}
}

?>
<div id="schema" style="height: <?php echo $height; ?>em; width: <?php echo $width; ?>em;">
<script<?php echo nonce(); ?>>
const tablePos = {<?php echo implode(",", $table_pos_js) . "\n"; ?>};
const tablePosDefault = {<?php echo implode(",", $table_pos_default) . "\n"; ?>};
const em = qs('#schema').offsetHeight / <?php echo $height; ?>;
document.onmousemove = schemaMousemove;
document.onmouseup = event => schemaMouseup(event, '<?php echo js_escape(DB); ?>');
</script>
<?php
foreach ($schema as $name => $table) {
	// the width is definite so that the browser doesn't have to measure the table to resolve the 100% of the references
	echo "<div class='table'" . on('mousedown', 'schemaMousedown') . " style='top: " . $table["pos"][0] . "em; left: " . $table["pos"][1] . "em; width: " . $table_width[$name] . "em;'>";
	echo '<a href="' . h(ME) . 'table=' . url_escape($name) . '"><b>' . h($name) . "</b></a>";

	foreach ($table["fields"] as $field) {
		$val = '<span' . type_class($field["type"])
			. ' title="' . h($field["type"] . ($field["length"] ? "($field[length])" : "") . ($field["null"] ? " NULL" : '')) . '">'
			. h($field["field"]) . '</span>';
		echo "<br>" . ($field["primary"] ? "<i>$val</i>" : $val);
	}

	foreach ((array) $table["references"] as $target_name => $refs) {
		foreach ($refs as $left => $ref) {
			$left1 = $left - $table["pos"][1];
			// a positive $left1 means that the target is in a column to the right, then the line leaves this table on its right edge
			// 100% is the width of the table which is not known here, calc() lets the browser compute it
			$style = ($left1 > 0 ? "left: 100%; width: calc($left1" . "em - 100%)" : "left: $left1" . "em");
			$width = ($left1 > 0 ? "100%" : (-$left1) . "em");
			$i = 0;
			foreach ($ref[0] as $source) {
				echo "\n<div class='references' title='" . h($target_name) . "' id='refs$left-" . ($i++) . "' style='$style"
					. "; top: " . $field_pos[$name][$source] . "em; padding-top: .5em;'>"
					. "<div style='border-top: 1px solid gray; width: $width;'></div></div>"
				;
			}
		}
	}

	foreach ((array) $referenced[$name] as $target_name => $refs) {
		foreach ($refs as $left => $targets) {
			$left1 = $left - $table["pos"][1];
			$i = 0;
			foreach ($targets as $target) {
				echo "\n<div class='references arrow' title='" . h($target_name) . "' id='refd$left-" . ($i++) . "' style='left: $left1" . "em; top: " . $field_pos[$name][$target] . "em;'>"
					. "<div style='height: .5em; border-bottom: 1px solid gray; width: " . (-$left1) . "em;'></div>"
					. "</div>"
				;
			}
		}
	}

	echo "\n</div>\n";
}

foreach ($schema as $name => $table) {
	foreach ((array) $table["references"] as $target_name => $refs) {
		if ($schema[$target_name]) { // otherwise table in another schema
			foreach ($refs as $left => $ref) {
				$min_pos = $height;
				$max_pos = -10;
				foreach ($ref[0] as $key => $source) {
					$pos1 = $table["pos"][0] + $field_pos[$name][$source];
					$pos2 = $schema[$target_name]["pos"][0] + $field_pos[$target_name][$ref[1][$key]];
					$min_pos = min($min_pos, $pos1, $pos2);
					$max_pos = max($max_pos, $pos1, $pos2);
				}
				echo "<div class='references' id='refl$left' style='left: $left" . "em; top: $min_pos"
					. "em; padding: .5em 0;'><div style='border-right: 1px solid gray; margin-top: 1px; height: " . ($max_pos - $min_pos) . "em;'></div></div>\n";
			}
		}
	}
}
?>
</div>
<p class="links"><a href="<?php echo h(ME . "schema=" . url_escape($SCHEMA)); ?>" id="schema-link"><?php echo lang(174); ?></a>
<?php
} elseif (isset($_GET["dump"])) {
	?>
<?php
$TABLE = $_GET["dump"];

if ($_POST && !$error) {
	$default = array("auto_increment" => '');
	foreach (array("type", "routine", "event", "trigger") as $support) {
		if (support($support)) {
			$default[$support . "s"] = '';
		}
	}
	save_settings(
		array_intersect_key($_POST + $default, array_flip(array("output", "format", "db_style", "schema_style", "table_style", "data_style")) + $default),
		"adminer_export"
	);
	$all = (DB == "" || $_GET["ns"] === ""); // all tables of the selected databases or schemas, set_schema() changes $_GET["ns"]
	$tables = array_flip((array) $_POST["tables"]) + array_flip((array) $_POST["data"]);
	$ext = dump_headers(
		(count($tables) == 1 ? key($tables) : DB),
		($all || count($tables) > 1)
	);
	$is_sql = preg_match('~sql~', $_POST["format"]);

	if ($is_sql) {
		echo "-- Adminer " . VERSION . " " . get_driver(DRIVER) . " " . str_replace("\n", " ", connection()->server_info) . " dump\n\n";
		if (JUSH == "sql") {
			echo "SET NAMES utf8;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
" . ($_POST["data_style"] ? "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
" : "") . "
";
			connection()->query("SET time_zone = '+00:00'");
			connection()->query("SET sql_mode = ''");
		}
	}

	$style = $_POST["db_style"];
	$databases = array(DB);
	if (DB == "") {
		$databases = $_POST["databases"];
		if (is_string($databases)) {
			$databases = explode("\n", rtrim(str_replace("\r", "", $databases), "\n"));
		}
	}

	foreach ((array) $databases as $db) {
		adminer()->dumpDatabase($db);
		if (connection()->select_db($db)) {
			if ($is_sql && $style) {
				echo use_sql($db, $style) . ";\n\n";
			}

			foreach (($_GET["ns"] === "" ? (array) $_POST["schemas"] : (DB != "" || !support("scheme") ? array("") : adminer()->schemas())) as $schema) {
				if ($schema != "") {
					if (DB == "" && information_schema(DB, $schema)) {
						continue;
					}
					set_schema($schema);
				}
				if ($is_sql && $_POST["schema_style"] && function_exists('Adminer\use_schema_sql')) {
					echo use_schema_sql($_GET["ns"], $_POST["schema_style"]) . ";\n\n";
				}

				$statuses = ($_POST["table_style"] || $_POST["data_style"] ? table_status('', true) : array());
				$exported = array(); // tables and views whose structure is exported
				$data_tables = array(); // tables and views whose data is exported
				foreach ($statuses as $name => $table_status) {
					if ($all || in_array($name, (array) $_POST["tables"])) {
						$exported[$name] = $table_status;
					}
					if ($all || in_array($name, (array) $_POST["data"])) {
						$data_tables[$name] = $table_status;
					}
				}

				if ($is_sql) {
					// the tables are dropped before the types and routines they use
					if ($_POST["table_style"] == "DROP+CREATE" && function_exists('Adminer\drop_sql')) {
						echo drop_sql($exported);
					}
					if ($_POST["data_style"] == "TRUNCATE+INSERT" && function_exists('Adminer\truncate_all_sql')) {
						$truncated = array();
						foreach ($data_tables as $name => $table_status) {
							// tables re-created below are empty, the others exist in the database and can hold data
							if (!is_view($table_status) && !($_POST["table_style"] == "DROP+CREATE" && isset($exported[$name]))) {
								$truncated[] = $name;
							}
						}
						echo truncate_all_sql($truncated);
					}
					$out = "";

					if ($_POST["types"]) {
						//! types are exported in alphabetical order, not in the order of their dependencies
						foreach (types() as $id => $type) {
							$definition = type_definition($id);
							$object = ($definition["kind"] == 'd' ? "DOMAIN" : "TYPE");
							if ($definition["definition"]) {
								$out .= ($style != 'DROP+CREATE' ? "DROP $object IF EXISTS " . table($type) . ";;\n" : "")
									. "CREATE $object " . table($type) . " $definition[definition];\n\n";
							} else {
								$out .= "-- Could not export type " . preg_replace('~[\r\n]+~', ' ', $type) . "\n\n"; // a line break in the name would end the comment
							}
						}
					}

					if ($_POST["routines"]) {
						foreach (routines() as $row) {
							$name = $row["ROUTINE_NAME"];
							$routine = $row["ROUTINE_TYPE"];
							$info = routine($row["SPECIFIC_NAME"], $routine);
							if ($info["definition"] != "") { // empty if only the definer and privileged users can see it, CREATE without it would be invalid
								$create = create_routine($routine, array("name" => $name) + $info);
								set_utf8mb4($create);
								$out .= ($style != 'DROP+CREATE' ? "DROP $routine IF EXISTS " . table($name) . ";;\n" : "") . "$create;\n\n";
							} else {
								$out .= "-- Could not export " . strtolower($routine) . " " . preg_replace('~[\r\n]+~', ' ', $name) . "\n\n"; // a line break in the name would end the comment
							}
						}
					}

					if ($_POST["events"]) {
						foreach (get_rows("SHOW EVENTS", null, "-- ") as $row) {
							$create = remove_definer(get_val("SHOW CREATE EVENT " . idf_escape($row["Name"]), 3));
							set_utf8mb4($create);
							$out .= ($style != 'DROP+CREATE' ? "DROP EVENT IF EXISTS " . idf_escape($row["Name"]) . ";;\n" : "") . "$create;;\n\n";
						}
					}

					echo ($out && JUSH == 'sql' ? "DELIMITER ;;\n\n$out" . "DELIMITER ;\n\n" : $out);
				}

				if ($_POST["table_style"] || $_POST["data_style"]) {
					$views = array();
					// partitions are created after their parent and hold its rows
					$partitions = array();
					$queue = array();
					foreach ($statuses as $name => $table_status) {
						if (isset($statuses[$table_status["partition_of"]])) {
							$partitions[$table_status["partition_of"]][] = $name;
						} else {
							$queue[] = $name;
						}
					}
					$ordered = array();
					while ($queue) {
						$name = array_shift($queue);
						$ordered[$name] = $statuses[$name];
						$queue = array_merge((array) $partitions[$name], $queue);
					}
					foreach ($ordered as $name => $table_status) {
						$table = array_key_exists($name, $exported);
						$data = (array_key_exists($name, $data_tables) && !array_intersect((array) $partitions[$name], array_keys($data_tables)));
						if ($table || $data) {
							$tmp_file = null;
							if ($ext == "tar") {
								$tmp_file = new TmpFile;
								ob_start(array($tmp_file, 'write'), 1e5);
							}

							adminer()->dumpTable($name, ($table ? $_POST["table_style"] : ""), (is_view($table_status) ? 2 : 0));
							if (is_view($table_status)) {
								$views[] = $name;
							} elseif ($data) {
								$fields = fields($name);
								$select = array("*");
								$convert_fields = convert_fields($fields, $fields);
								if ($convert_fields) {
									$select[] = substr($convert_fields, 2); // 2 - strlen(", ")
								}
								adminer()->dumpData($name, $_POST["data_style"], "", $select); // empty query - the driver selects the rows
							}
							if ($is_sql && $_POST["triggers"] && $table && ($triggers = trigger_sql($name))) {
								echo "\nDELIMITER ;;\n$triggers\nDELIMITER ;\n";
							}

							if ($ext == "tar") {
								ob_end_flush();
								tar_file((DB != "" ? "" : "$db/") . "$name.csv", $tmp_file);
							} elseif ($is_sql) {
								echo "\n";
							}
						}
					}

					// add FKs after creating tables (except in MySQL which uses SET FOREIGN_KEY_CHECKS=0)
					if ($is_sql && $_POST["table_style"] && function_exists('Adminer\foreign_keys_sql')) {
						foreach ($exported as $name => $table_status) {
							if (!is_view($table_status)) {
								echo foreign_keys_sql($name);
							}
						}
					}

					if ($is_sql) { // views are exported by the loop above in other formats
						foreach ($views as $view) {
							adminer()->dumpTable($view, $_POST["table_style"], 1);
						}
					}

					if ($ext == "tar") {
						echo pack("x1024"); // TAR ends with two zero blocks
					}
				}
			}
		}
	}

	adminer()->dumpFooter();
	exit;
}

page_header(lang(91), $error, ($_GET["export"] != "" ? array("table" => $_GET["export"]) : array()), h(DB));
?>

<form method="post">
<table class="layout">
<?php
$db_style = array('', 'USE', 'DROP+CREATE', 'CREATE');
$schema_style = (JUSH == "mssql" ? array('', 'DROP+CREATE', 'CREATE') : $db_style); // MS SQL has nothing like search_path
$table_style = array('', 'DROP+CREATE', 'CREATE');
$data_style = array('', 'TRUNCATE+INSERT', 'INSERT');
if (JUSH == "sql") { //! use insertUpdate() in all drivers
	$data_style[] = 'INSERT+UPDATE';
}
$row = get_settings("adminer_export");
if (!$row) {
	$row = array("output" => "text", "format" => "sql", "db_style" => (DB != "" ? "" : "CREATE"), "schema_style" => "", "table_style" => "DROP+CREATE", "data_style" => "INSERT");
}

echo "<tr><th>" . lang(175) . "<td>" . html_radios("output", adminer()->dumpOutput(), $row["output"]) . "\n";

echo "<tr><th>" . lang(176) . "<td>" . html_radios("format", adminer()->dumpFormat(), $row["format"]) . "\n";

echo (JUSH == "sqlite" ? "" : "<tr><th>" . lang(17) . "<td>" . html_select('db_style', $db_style, $row["db_style"])
	. (support("type") ? checkbox("types", 1, $row["types"], lang(0)) : "")
	. (support("routine") ? checkbox("routines", 1, $row["routines"], lang(87)) : "")
	. (support("event") ? checkbox("events", 1, $row["events"], lang(89)) : "")
);

echo (function_exists('Adminer\use_schema_sql') ? "<tr><th>" . lang(16) . "<td>" . html_select('schema_style', $schema_style, $row["schema_style"]) : "");

echo "<tr><th>" . lang(151) . "<td>" . html_select('table_style', $table_style, $row["table_style"])
	. checkbox("auto_increment", 1, $row["auto_increment"], lang(67))
	. (support("trigger") ? checkbox("triggers", 1, $row["triggers"], lang(169)) : "")
;

echo "<tr><th>" . lang(177) . "<td>" . html_select('data_style', $data_style, $row["data_style"]);
?>
</table>
<?php adminer()->dumpPrint(); ?>
<p><input type='submit' value='<?php echo lang(91); ?>'>
<?php echo input_token(); ?>

<table<?php echo on('click', 'dumpClick'); ?>>
<?php
$prefixes = array();
if ($_GET["ns"] === "" && support("scheme")) { // a driver without schemas has none to list even with an empty ns in the URL
	echo "<thead><tr><th style='text-align: left;'>";
	echo "<label class='block'><input type='checkbox' id='check-schemas' checked class='jsonly' title='" . lang(178) . "'"
		. on('click', 'formCheck', '^schemas\[') . ">" . lang(16) . "</label>";
	echo "<tbody>\n";
	foreach (adminer()->schemas() as $schema) {
		if (!information_schema(DB, $schema)) {
			echo "<tr><td>" . checkbox("schemas[]", $schema, true, $schema, "", "block") . "\n";
		}
	}
} elseif (DB != "") {
	$checked = ($TABLE != "" ? "" : " checked");
	echo "<thead><tr>";
	echo "<th style='text-align: left;'><label class='block'><input type='checkbox' id='check-tables'$checked class='jsonly' title='" . lang(178) . "'"
		. on('click', 'formCheck', '^tables\[') . ">" . lang(159) . "</label>";
	echo "<th style='text-align: right;'><label class='block'>" . lang(177) . "<input type='checkbox' id='check-data'$checked class='jsonly' title='" . lang(178) . "'"
		. on('click', 'formCheck', '^data\[') . "></label>";
	echo "<tbody>\n";

	$views = "";
	$tables_list = tables_list();
	foreach ($tables_list as $name => $type) {
		$prefix = preg_replace('~_.*~', '', $name);
		$checked = ($TABLE == "" || $TABLE == (substr($TABLE, -1) == "%" ? "$prefix%" : $name)); //! % may be part of table name
		$print = "<tr><td>" . checkbox("tables[]", $name, $checked, $name, "", "block");
		if ($type !== null && !preg_match('~table~i', $type)) {
			$views .= "$print\n";
		} else {
			echo "$print<td align='right'><label class='block'><span id='Rows-" . h($name) . "'></span>" . checkbox("data[]", $name, $checked) . "</label>\n";
		}
		$prefixes[$prefix]++;
	}
	echo $views;

	if ($tables_list) {
		echo script("ajaxSetHtml('" . js_escape(ME) . "script=db');");
	}

} else {
	$databases = adminer()->databases();
	echo "<thead><tr><th style='text-align: left;'>";
	echo "<label class='block'>"
		. ($databases
			? "<input type='checkbox' id='check-databases'" . ($TABLE == "" ? " checked" : "") . " class='jsonly' title='" . lang(178) . "'" . on('click', 'formCheck', '^databases\[') . ">"
			: "")
		. lang(17)
		. "</label>"
	;
	echo "<tbody>\n";
	if ($databases) {
		foreach ($databases as $db) {
			if (!information_schema($db)) {
				$prefix = preg_replace('~_.*~', '', $db);
				echo "<tr><td>" . checkbox("databases[]", $db, $TABLE == "" || $TABLE == "$prefix%", $db, "", "block") . "\n";
				$prefixes[$prefix]++;
			}
		}
	} else {
		echo "<tr><td><textarea name='databases' rows='10' cols='20'></textarea>";
	}
}
?>
</table>
</form>
<?php
$first = true;
foreach ($prefixes as $key => $val) {
	if ($key != "" && $val > 1) {
		echo ($first ? "<p>" : " ") . "<a href='" . h(ME) . "dump=" . url_escape("$key%") . "'>" . h($key) . "</a>";
		$first = false;
	}
}

} elseif (isset($_GET["privileges"])) {
	?>
<?php
page_header(lang(86));

echo '<p class="links"><a href="' . h(ME) . 'user=">' . lang(179) . "</a>";

$result = connection()->query("SELECT User, Host FROM mysql." . (DB == "" ? "user" : "db WHERE " . q(DB) . " LIKE Db") . " ORDER BY Host, User");
$grant = $result;
if (!$result) {
	// list logged user, information_schema.USER_PRIVILEGES lists just the current user too
	$result = connection()->query("SELECT SUBSTRING_INDEX(CURRENT_USER, '@', 1) AS User, SUBSTRING_INDEX(CURRENT_USER, '@', -1) AS Host");
}

echo "<form><p>\n";
hidden_fields_get();
echo input_hidden("db", DB);
echo ($grant ? "" : input_hidden("grant"));
echo "<table class='odds'>\n";
echo "<thead><tr><th>" . lang(50) . "<th>" . lang(48) . "<td class='hover'><tbody>\n";

$i = 0;
while ($row = $result->fetch_assoc()) {
	$id = "user-" . ($i++);
	echo "<tr><td id='$id'>" . h($row["User"]);
	echo "<td id='$id-host'>" . h($row["Host"]);
	echo '<td class="hover"><a href="' . h(ME . 'user=' . url_escape($row["User"]) . '&host=' . url_escape($row["Host"])) . '"'
		. " id='$id-edit' aria-labelledby='$id-edit $id $id-host'>" . lang(20) . "</a>\n";
}

if (!$grant || DB != "") {
	echo "<tr><td><input name='user' autocapitalize='off'>";
	echo "<td><input name='host' value='localhost' autocapitalize='off'>";
	echo "<td class='hover'><input type='submit' value='" . lang(20) . "'>\n";
}

echo "</table>\n";
echo "</form>\n";

} elseif (isset($_GET["sql"])) {
	?>
<?php
$line_comment = driver()->lineComment();
$space = "(?:\\s|\xEF\xBB\xBF|" . driver()->blockComment() . "[\s\S]*?\\*/|(?:$line_comment)[^\n]*\n?|--\r?\n)"; // BOM - SQLite skips it
// PHP doesn't support setting SQLITE_LIMIT_ATTACHED; SQLite skips empty statements, a leading ; is possible with DELIMITER
$sqlite_attach = "~^(?:$space|;)*+(ATTACH|VACUUM\\b.*\\bINTO)\\b~is";

if (!$error && $_POST["export"] && JUSH == "sqlite" && preg_match($sqlite_attach, $_POST["query"], $match) !== 0) {
	$error = lang(180, preg_match('~ATTACH~i', $match[1]) ? 'ATTACH' : 'VACUUM INTO');
}

if (!$error && $_POST["export"]) {
	save_settings(array("output" => $_POST["output"], "format" => $_POST["format"]), "adminer_import");
	dump_headers("sql");
	if ($_POST["format"] == "sql") {
		echo "$_POST[query]\n";
	} else {
		adminer()->dumpTable("", "");
		adminer()->dumpData("", "table", $_POST["query"]);
		adminer()->dumpFooter();
	}
	exit;
}

if (!$error && $_POST["val"]) { // modified by Ctrl+click in the result, the button name is not sent by the implicit submission
	$affected = 0;
	$success = true;
	$cells = array(); // data-name => HTML of the stored value
	$rows_count = 0;
	foreach ($_POST["val"] as $rows) {
		$rows_count += count($rows);
	}
	$begin = $rows_count > 1 && driver()->begin();
	foreach ($_POST["val"] as $table_idf => $rows) {
		$table = bracket_escape($table_idf, true); // true - back
		$fields = fields($table);
		$table_indexes = indexes($table);
		foreach ($rows as $idf => $row) {
			parse_str(bracket_escape($idf, true), $where); // true - back
			$unique = array();
			foreach ($where["where"] as $key => $val) {
				$unique[bracket_escape($key, true)] = $val; // true - back
			}
			// the condition must identify a single row, otherwise the UPDATE would affect the other ones
			if (!$fields || $where["null"] || array_diff_key($unique, $fields) || !unique_array($unique, $table_indexes)) {
				$success = false;
				break 2;
			}
			$set = array();
			$select = array(); // column identifier in the request => column name
			foreach ($row as $key_idf => $val) {
				$key = bracket_escape($key_idf, true); // true - back
				$field = idx($fields, $key);
				if (!$field) { // the column is offered only if it exists so this is a forged request
					$success = false;
					break 3;
				}
				// a generated column and a missing privilege are reported by the database
				$set[idf_escape($key)] = (preg_match('~char|text~', $field["type"]) || $val != "" ? adminer()->processInput($field, $val) : "NULL");
				$select[$key_idf] = $key;
			}
			$query_where = where($where, $fields);
			if (!driver()->update($table, $set, " WHERE $query_where", 0, " ")) { // no limit, the condition is unique
				$success = false;
				break 2;
			}
			$affected += connection()->affected_rows;
			// read the values back, the database can silently modify them, e.g. a date or a too long string
			$columns = array();
			foreach ($select as $key) {
				$columns[] = idf_escape($key);
			}
			$updated = driver()->select($table, $columns, array($query_where), $columns);
			$new_row = ($updated ? $updated->fetch_row() : array());
			$j = 0;
			foreach ($select as $key_idf => $key) {
				$field = $fields[$key];
				// the same stub as in print_select_result()
				$stub = array('type' => (preg_match('~binary~', $field["type"]) ? 'blob' : $field["type"]));
				$cells["val[$table_idf][$idf][$key_idf]"] = select_value(idx($new_row, $j++), "", $stub, null);
			}
		}
	}
	if ($begin && $success) {
		$success = driver()->commit();
	}
	queries_redirect(null, lang(181, $affected), $success);
	if ($begin && !$success) {
		driver()->rollback(); // after queries_redirect() to not overwrite error
	}
	// the values are sent only by sqlSave() so the response is always processed by JavaScript
	page_headers();
	page_messages($error);
	foreach ($cells as $name => $val) {
		echo "<div data-name='" . h($name) . "' hidden>$val</div>\n";
	}
	exit;
}

restart_session();
$history_all = &get_session("queries");
$history = &$history_all[DB];
if (!$error && $_POST["clear"]) {
	$history = array();
	redirect(remove_from_uri("history"));
}
stop_session();

$adminer_export = get_settings("adminer_import"); // match settings in select, not in dump
if ($_POST && $adminer_export) { //! delete on 2026-09-26
	save_settings($adminer_export, "adminer_import"); // drop HttpOnly set by older versions so that JS export can write the cookie
}

page_header((isset($_GET["import"]) ? lang(90) : lang(79)), $error);
$error_line = 0; // the line of the first error in the <textarea>, counted from 1

/** Get the line of an error in the <textarea>
* @param string $text the whole <textarea>
* @param int $offset the position of $query in $text
* @param int $line the line of the error in $query, 0 for the first line skipping the leading whitespace
* @return int counted from 1
*/
function query_error_line(string $text, int $offset, string $query, int $line): int {
	// substr() - substr_count() with the zero length warns in PHP < 8
	return substr_count(substr($text, 0, $offset), "\n") + ($line ?: substr_count(substr($query, 0, strspn($query, " \t\r\n")), "\n") + 1);
}

if (!$error && $_POST && !(isset($_GET["import"]) && adminer()->importProcess())) {
	$delimiter = driver()->delimiter;
	$fp = false;
	$filename = "";
	if (!isset($_GET["import"])) {
		$query = $_POST["query"];
	} elseif ($_POST["webfile"]) {
		$sql_file_path = adminer()->importServerPath();
		$sql_file_path = (file_exists($sql_file_path) ? $sql_file_path : "compress.zlib://$sql_file_path.gz");
		$filename = basename($sql_file_path);
		$fp = @fopen($sql_file_path, "rb");
		$query = ($fp ? fread($fp, 1e6) : false);
	} else {
		$query = get_file("sql_file", true, $delimiter);
		$filename = implode(", ", (array) $_FILES["sql_file"]["name"]);
	}

	if (is_string($query)) { // get_file() returns error as number, fread() as false
		if (($memory_limit = ini_bytes("memory_limit")) != "-1") {
			ini_set("memory_limit", max($memory_limit, strval(2 * strlen($query) + memory_get_usage() + 8e6))); // 2 - substr and trim, 8e6 - other variables
		}

		if ($query != "" && strlen($query) < 1e6) { // don't add big queries
			$q = $query . (preg_match("~$delimiter\\s*\$~", $query) ? "" : $delimiter); //! doesn't work with DELIMITER |
			if (!$history || first(end($history)) != $q) { // no repeated queries
				restart_session();
				$history[] = array($q, time()); //! add elapsed time
				set_session("queries", $history_all); // required because reference is unlinked by stop_session()
				stop_session();
			}
		}

		$offset = 0;
		$query_offset = 0; // the position of $query in the <textarea>
		$empty = true;
		$copy = false; // PostgreSQL COPY ... FROM stdin
		$meta = false; // psql \connect
		$connection2 = connect(); // connection for exploring indexes and EXPLAIN (to not replace FOUND_ROWS()) //! PDO - silent error
		if ($connection2 && DB != "") {
			$connection2->select_db(DB);
			if ($_GET["ns"] != "") {
				set_schema($_GET["ns"], $connection2);
			}
		}
		$commands = 0;
		$errors = array();
		$quote_start = driver()->quoteStart();
		$total_start = microtime(true);

		while ($query != "") {
			if (!$offset && preg_match("~^$space*+DELIMITER\\s+(\\S+)~i", $query, $match)) {
				$delimiter = preg_quote($match[1]);
				$query = substr($query, strlen($match[0]));
				$query_offset += strlen($match[0]);
			} elseif (!$offset && JUSH == 'pgsql' && preg_match("~^($space*+COPY\\s+)[^;]+\\s+FROM\\s+stdin;~i", $query, $match)) {
				$delimiter = "\n\\\\\\.\r?\n";
				$copy = true;
				$offset = strlen($match[0]);
			} elseif (!$offset && JUSH == 'pgsql' && preg_match("~^$space*+\\\\connect[ \t][^\n]*~", $query, $match)) { // psql meta-command ends at the end of line
				$delimiter = "\n";
				$meta = true;
				$offset = strlen($match[0]);
			} else {
				preg_match("($delimiter\\s*|$quote_start|\$)", $query, $match, PREG_OFFSET_CAPTURE, $offset); // always matches
				list($found, $pos) = $match[0];
				if (!$found && $fp && !feof($fp)) {
					$query .= fread($fp, 1e5);
				} else {
					if (!$found && rtrim($query) == "") {
						break;
					}
					$offset = $pos + strlen($found);

					if ($found && !preg_match("(^$delimiter)", $found)) { // find matching quote or comment end
						$quote_end = driver()->quoteEnd($found);
						while (preg_match("($quote_end|\$)s", $query, $match, PREG_OFFSET_CAPTURE, $offset)) {
							$s = $match[0][0];
							if (!$s && $fp && !feof($fp)) {
								$query .= fread($fp, 1e5);
							} else {
								$offset = $match[0][1] + strlen($s);
								if (!$match[1]) { // not an escape sequence
									break;
								}
							}
						}

					} else { // end of a query
						$q = substr($query, 0, $pos + ($copy ? 3 : 0)); // 3 - pass "\n\\." to PostgreSQL COPY
						$query = substr($query, $offset);
						$q_offset = $query_offset;
						$query_offset += $offset;
						$offset = 0;
						if ($copy || $meta) { // the COPY and meta-command delimiters are valid only for the single query
							$delimiter = driver()->delimiter;
							$copy = false;
							$meta = false;
						}
						$code = "<code class='jush-" . JUSH . "'>" . adminer()->sqlCommandQuery($q) . "</code>";
						if (preg_match("~^$space*+\$~", $q)) { // non-executable comment
							echo ($_POST["only_errors"] ? "" : "<pre>$code</pre>\n");
							continue;
						}
						$empty = false;
						$commands++;
						$print = "<pre id='sql-$commands'>$code</pre>\n";
						if (JUSH == "sqlite" && preg_match($sqlite_attach, $q, $match) !== 0) {
							echo $print;
							echo "<p class='error'>" . lang(180, preg_match('~ATTACH~i', $match[1]) ? 'ATTACH' : 'VACUUM INTO') . "\n";
							$errors[] = " <a href='#sql-$commands'>$commands</a>";
							if (!$error_line && !isset($_GET["import"])) {
								$error_line = query_error_line($_POST["query"], $q_offset, $q, 0);
							}
							if ($_POST["error_stops"]) {
								break;
							}
						} else {
							if (!$_POST["only_errors"]) {
								echo $print;
								ob_flush();
								flush(); // can take a long time - show the running query
							}
							$start = microtime(true);
							//! don't allow changing of character_set_results, convert encoding of displayed query
							if (JUSH == "pgsql" && preg_match("~^$space*+\\\\connect\\s+(\"(?:[^\"]|\"\")+\"|[^\\s\";]+)\\s*;*\\s*\$~", $q, $match)) { // trailing semicolons are ignored like in psql
								$db = idf_unescape($match[1]);
								if (connection()->select_db($db)) {
									if ($connection2) {
										$connection2->select_db($db);
									}
									echo ($_POST["only_errors"] ? "" : "<p class='message'>" . lang(17) . ": " . h($db) . " <span class='time'>(" . format_time($start) . ")</span>\n");
									continue;
								}
								// the error set by select_db() is printed below
							} elseif (connection()->multi_query($q) && $connection2 && preg_match("~^$space*+USE\\b~i", $q)) {
								$connection2->query($q);
							}

							do {
								$result = connection()->store_result();

								if (connection()->error) {
									echo ($_POST["only_errors"] ? $print : "");
									echo "<p class='error'>" . lang(182) . (connection()->errno ? " (" . connection()->errno . ")" : "") . ": " . adminer()->error() . "\n";
									$errors[] = " <a href='#sql-$commands'>$commands</a>";
									if (!$error_line && !isset($_GET["import"])) {
										$error_line = query_error_line($_POST["query"], $q_offset, $q, driver()->errorLine($q));
									}
									if ($_POST["error_stops"]) {
										break 2;
									}

								} else {
									$link = ME . "sql=" . url_escape(trim($q));
									$time = " <span class='time'>(" . format_time($start) . ")</span>"
										// 100 - the expected length of the origin counted by sqlSubmit()
										. (strlen($link) < adminer()->sqlUrlLength() - 100 ? " <a href='" . h($link) . "'>" . lang(20) . "</a>" : "")
									;
									$affected = connection()->affected_rows; // getting warnings overwrites this
									$warnings = ($_POST["only_errors"] ? "" : driver()->warnings());
									$warnings_id = "warnings-$commands";
									if ($warnings) {
										$time .= ", <a href='#$warnings_id' class='toggle'>" . lang(62) . "</a>";
									}
									$explain = "";
									$explain_id = "explain-$commands";
									if (is_object($result)) {
										$limit = $_POST["limit"];
										$num_rows = $limit;
										$edit = !$_POST["only_errors"]; // the values can be modified only if the Save button is printed
										if ($edit) {
											// the result must be inside the form to send the modified values
											echo "<form method='post'>\n";
										}
										$orgtables = print_select_result($result, $connection2, array(), $num_rows, $edit);
										if (!$_POST["only_errors"]) {
											$num_rows = max($result->num_rows, $num_rows); // native num_rows holds the count before LIMIT
											echo "<p class='sql-footer'>" . ($num_rows ? ($limit && $num_rows > $limit ? lang(183, $limit) : "") . lang(184, $num_rows) : "");
											echo $time;
											if ($connection2 && preg_match("~^($space|\\()*+SELECT\\b~i", $q) && ($explain = adminer()->explain($connection2, $q, $orgtables)) != "") {
												echo ", <a href='#$explain_id' class='toggle'>Explain</a>";
											}
											if ($edit) { // at least one value can be modified
												// the button must precede the export button, the implicit submission uses the first one
												echo ", <input type='submit' name='save' value='" . lang(24) . "' class='jsonly' disabled"
													. " title='" . lang(185) . "'" . on('click', 'sqlSave', lang(27)) . ">"
												;
											}
											$id = "export-$commands";
											echo ", <a href='#$id' class='toggle'>" . lang(91) . "</a><span id='$id' class='hidden'>: "
												. html_select("output", adminer()->dumpOutput(), $adminer_export["output"]) . " "
												. html_select("format", adminer()->dumpFormat(), $adminer_export["format"])
												. input_hidden("query", $q)
												. "<input type='submit' name='export' value='" . lang(91) . "'"
												. ($limit ? "" : on('click', 'sqlExport')) . ">" // JS export requires all rows in the table
												. input_token() . "</span>\n"
												. "</form>\n"
											;
										}

									} else {
										if (preg_match("~^$space*+(CREATE|DROP|ALTER)$space++(DATABASE|SCHEMA)\\b~i", $q)) {
											restart_session();
											set_session("dbs", null); // clear cache
											stop_session();
										}
										if (!$_POST["only_errors"]) {
											echo "<p class='message' title='" . h(connection()->info) . "'>" . lang(186, $affected) . "$time\n";
										}
									}
									echo ($warnings ? "<div id='$warnings_id' class='hidden'>\n$warnings</div>\n" : "");
									echo ($explain != "" ? "<div id='$explain_id' class='hidden explain'>\n$explain</div>\n" : "");
								}

								$start = microtime(true);
							} while (connection()->next_result());
						}
					}

				}
			}
		}

		if ($empty) {
			echo "<p class='message'>" . lang(187) . "\n";
		} else {
			$in_transaction = connection()->inTransaction(); // ROLLBACK doesn't report whether it did anything
			driver()->rollback(); // an unfinished transaction would break the following queries (e.g. in the menu)
			if ($in_transaction) {
				echo "<pre><code class='jush-" . JUSH . "'>ROLLBACK" . (JUSH == "mssql" ? " TRANSACTION" : "") . " -- Adminer</code></pre>\n"; // print even with only_errors - the data was discarded
			}
			if ($_POST["only_errors"]) {
				echo "<p class='message'>" . ($filename != "" ? "<b>" . h($filename) . ":</b> " : "") . lang(188, $commands - count($errors));
				echo " <span class='time'>(" . format_time($total_start) . ")</span>\n";
			} elseif ($errors && $commands > 1) {
				echo "<p class='error'>" . lang(182) . ": " . implode("", $errors) . "\n";
			}
		}
		//! MS SQL - SET SHOWPLAN_ALL OFF

	} else {
		echo "<p class='error'>" . upload_error($query) . "\n";
	}
}
?>

<form method="post" enctype="multipart/form-data" id="form"<?php
$upload_progress = "";
if (!isset($_GET["import"])) {
	echo on('submit', 'sqlSubmit', remove_from_uri("sql|limit|error_stops|only_errors|history"), adminer()->sqlUrlLength());
} else {
	echo on_upload_progress($upload_progress);
}
?>>
<?php
$execute = "<input type='submit' value='" . lang(189) . "' title='Ctrl+Enter'>";
if (!isset($_GET["import"])) {
	$q = $_GET["sql"]; // overwrite $q from if ($_POST) to save memory
	if ($_POST) {
		$q = $_POST["query"];
	} elseif ($_GET["history"] == "all") {
		$q = $history;
	} elseif ($_GET["history"] != "") {
		$q = idx($history[$_GET["history"]], 0);
	}
	echo "<p>";
	textarea("query", $q, 20, 80, JUSH, $error_line, "title");
	echo ($_POST ? "" : script("qs('textarea').focus();"));
	echo "<p>";
	adminer()->sqlPrintAfter();
	echo "$execute\n";
	echo "<label>" . lang(190) . ": <input type='number' name='limit' class='size' value='" . h($_POST ? $_POST["limit"] : $_GET["limit"]) . "'></label>\n";

} else {
	$gz = (extension_loaded("zlib") ? "[.gz]" : "");
	echo "<fieldset><legend>" . lang(191) . "</legend><div>";
	echo ($upload_progress ? input_hidden(ini_get("session.upload_progress.name"), $upload_progress) : ""); // the field must precede the file field, https://www.php.net/session.upload-progress
	echo "<label for='sql-file'>SQL$gz</label>: " . file_input(" name='sql_file[]' id='sql-file' multiple", "\n$execute");
	echo ($upload_progress ? " <progress class='jsonly hidden' max='1' value='0'></progress>" : "");
	echo "</div></fieldset>\n";
	$importServerPath = adminer()->importServerPath();
	if ($importServerPath) {
		echo "<fieldset><legend>" . lang(192) . "</legend><div>";
		echo lang(193, "<code>" . h($importServerPath) . "$gz</code>");
		echo " <input type='submit' name='webfile' value='" . lang(194) . "'>";
		echo "</div></fieldset>\n";
	}
	adminer()->importPrint();
	echo "<p>";
}

echo checkbox("error_stops", 1, ($_POST ? $_POST["error_stops"] : isset($_GET["import"]) || $_GET["error_stops"]), lang(195)) . "\n";
echo checkbox("only_errors", 1, ($_POST ? $_POST["only_errors"] : isset($_GET["import"]) || $_GET["only_errors"]), lang(196)) . "\n";
echo input_token();

if (!isset($_GET["import"]) && $history) {
	print_fieldset("history", lang(197), $_GET["history"] != "");
	for ($val = end($history); $val; $val = prev($history)) { // not array_reverse() to save memory
		$key = key($history);
		list($q, $time, $elapsed) = $val;
		$id = "history-$key";
		echo '<div><a href="' . h(ME . "sql=&history=$key") . "\" class='hover' id='$id' aria-labelledby='$id $id-query'>" . lang(20) . "</a>"
			. " <span class='time' title='" . @date('Y-m-d', $time) . "'>" . @date("H:i:s", $time) . "</span>" // @ - time zone may be not set
			. " <code class='sql jush-" . JUSH . "' id='$id-query'>" . shorten_utf8(preg_replace('~\s+~', ' ', ltrim(preg_replace("~^(?:$line_comment).*~m", '', $q))), 80, "</code>")
			. ($elapsed ? " <span class='time'>($elapsed)</span>" : "")
			. "</div>\n"
		;
	}
	echo "<input type='submit' name='clear' value='" . lang(198) . "'>\n";
	echo "<a href='" . h(ME . "sql=&history=all") . "'>" . lang(199) . "</a>\n";
	echo "</div></fieldset>\n";
}
?>
</form>
<?php
} elseif (isset($_GET["edit"])) {
	?>
<?php
$TABLE = $_GET["edit"];
$fields = fields($TABLE);
// index.php routes here also from Select which prints the same form for the checked rows, so it serves four modes told apart by two independent conditions:
// $update - modify existing rows (Edit) instead of inserting a new one (Insert, Clone); isset($_GET["select"]) - the form can affect more than one row (Clone, Edit from Select)
$where = (isset($_GET["select"])
	? ($_POST["check"] && count($_POST["check"]) == 1 ? where_check($_POST["check"][0], $fields) : "")
	: where($_GET, $fields)
);
$update = (isset($_GET["select"]) ? $_POST["edit"] : $where);
foreach ($fields as $name => $field) {
	if ((!$update && !isset($field["privileges"]["insert"])) || adminer()->fieldName($field) == "") {
		unset($fields[$name]);
	}
}

if ($_POST && !$error && !isset($_GET["select"])) {
	$location = relative_uri((string) $_POST["referer"]); // the field is sent by the browser so it can point anywhere
	if ($_POST["insert"]) { // continue edit or insert
		//! it should redirect to Select if the values in ?where changed (handled only in JS)
		$location = ($update ? null : relative_uri());
	} elseif (!preg_match('~^.+&select=.+$~', $location)) {
		$location = ME . "select=" . url_escape($TABLE);
	}

	$indexes = indexes($TABLE);
	$unique_array = unique_array($_GET["where"], $indexes);
	$query_where = "\nWHERE $where";

	if (isset($_POST["delete"])) {
		queries_redirect(
			$location,
			lang(200),
			driver()->delete($TABLE, $query_where, $unique_array ? 0 : 1)
		);

	} else {
		$set = array();
		foreach ($fields as $name => $field) {
			$val = process_input($field);
			if ($val !== false && $val !== null) {
				$set[idf_escape($name)] = $val;
			}
		}

		if ($update) {
			if (!$set) {
				redirect($location);
			}
			queries_redirect(
				$location,
				lang(201),
				driver()->update($TABLE, $set, $query_where, $unique_array ? 0 : 1)
			);
			if (is_ajax()) {
				page_headers();
				page_messages($error);
				exit;
			}
		} else {
			$result = driver()->insert($TABLE, $set);
			$last_id = ($result ? last_id($result) : 0);
			queries_redirect($location, lang(202, ($last_id ? " $last_id" : "")), $result); //! link
		}
	}
}

$row = null;
$query = "";
$time = "";
if ($where) {
	$select = array();
	$select_print = array("*"); // the columns are listed only because of the privileges, printing * is shorter
	foreach ($fields as $name => $field) {
		if (isset($field["privileges"]["select"])) {
			$as = ($_POST["clone"] && $field["auto_increment"] ? "''" : convert_field($field));
			$column = ($as ? "$as AS " : "") . idf_escape($name);
			$select[] = $column;
			if ($as) {
				$select_print[] = $column; // * doesn't cover the conversions
			}
		}
	}
	$row = array();
	if (!support("table")) {
		$select = array("*");
		$select_print = $select;
	}
	if ($select) {
		$start = microtime(true);
		$result = driver()->select($TABLE, $select, array($where), $select, array(), (isset($_GET["select"]) ? 2 : 1));
		// only the column list is replaced, a single column is contained also in the condition
		$query = str_replace("SELECT " . implode(", ", $select), "SELECT " . implode(", ", $select_print), driver()->query);
		$time = format_time($start);
		if (!$result) {
			$error = adminer()->error();
		} else {
			$row = $result->fetch_assoc();
			if (!$row) { // MySQLi returns null
				$row = false;
			}
		}
		if (isset($_GET["select"]) && (!$row || $result->fetch_assoc())) { // $result->num_rows != 1 isn't available in all drivers
			$row = null;
		}
	}
}

if (!$fields && driver()->primary != "") {
	if (!$where) { // insert
		$result = driver()->select($TABLE, array("*"), array(), array("*"));
		$row = ($result ? $result->fetch_assoc() : false);
		if (!$row) {
			$row = array(driver()->primary => "");
		}
	}
	if ($row) {
		foreach ($row as $key => $val) {
			if (!$where) {
				$row[$key] = null;
			}
			$fields[$key] = array("field" => $key, "null" => ($key != driver()->primary), "auto_increment" => ($key == driver()->primary));
		}
	}
}

if ($_POST["save"]) {
	$post_fields = array();
	foreach ((array) $_POST["fields"] as $key => $val) {
		$post_fields[bracket_escape($key, true)] = $val;
	}
	$row = $post_fields + ($row ? $row : array());
}

edit_form($TABLE, $fields, $row, $update, $error, $query, $time);

} elseif (isset($_GET["create"])) {
	?>
<?php
/** Get referencable tables with single column primary key except self
* @return array<string, Field> [$table_name => $field]
*/
function referencable_primary(string $self): array {
	$return = array(); // table_name => field
	foreach (table_status('', true) as $table_name => $table) {
		if ($table_name != $self && !$table["dependent"] && fk_support($table)) {
			foreach (fields($table_name) as $field) {
				if ($field["primary"]) {
					if ($return[$table_name]) { // multi column primary key
						unset($return[$table_name]);
						break;
					}
					$return[$table_name] = $field;
				}
			}
		}
	}
	return $return;
}

$TABLE = $_GET["create"];
$partition_by = driver()->partitionBy;
$partitions_info = ($partition_by && $TABLE != "" ? driver()->partitionsInfo($TABLE) : array());

$referencable_primary = referencable_primary($TABLE);
$foreign_keys = array();
foreach ($referencable_primary as $table_name => $field) {
	$foreign_keys[str_replace("`", "``", $table_name) . "`" . str_replace("`", "``", $field["field"])] = $table_name; // not idf_escape() - used in JS
}

$orig_fields = array();
$table_status = array();
$not_found = false;
if ($TABLE != "") {
	$orig_fields = fields($TABLE);
	$table_status = table_status1($TABLE);
	$not_found = (count($table_status) < 2); // there's only the Name field
}
$alterable = ($TABLE == "" || driver()->supportsAlterTable($table_status)); // e.g. a virtual table can be only renamed and dropped

$row = $_POST;
$row["fields"] = (array) $row["fields"];
if ($row["auto_increment_col"]) {
	$row["fields"][$row["auto_increment_col"]]["auto_increment"] = true;
}

if ($_POST && !$error) {
	save_settings(array("comments" => $_POST["comments"], "defaults" => $_POST["defaults"]));
}

if ($_POST && !process_fields($row["fields"]) && !$error) {
	if ($_POST["drop"]) {
		queries_redirect(substr(ME, 0, -1), lang(203), drop_tables(array($TABLE)));
	} else {
		$fields = array();
		$all_fields = array();
		$use_all_fields = false;
		$foreign = array();
		$orig_field = reset($orig_fields);
		$after = " FIRST";

		foreach ($row["fields"] as $field) {
			$foreign_key = $foreign_keys[$field["type"]];
			$type_field = ($foreign_key !== null ? $referencable_primary[$foreign_key] : $field); //! can collide with user defined type
			if ($field["field"] != "") {
				if (!$field["generated"]) {
					$field["default"] = null;
				}
				$field["default_sql"] = ($field["generated"] == "DEFAULT SQL");
				$process_field = process_field($field, $type_field);
				$all_fields[] = array($field["orig"], $process_field, $after);
				if (!$orig_field || $process_field !== process_field($orig_field, $orig_field)) {
					$fields[] = array($field["orig"], $process_field, $after);
					if ($field["orig"] != "" || $after || (JUSH == "sqlite" && $field["comment"] != "")) { // SQLite can't add a column with a comment
						$use_all_fields = true;
					}
				}
				if ($foreign_key !== null) {
					$foreign[idf_escape($field["field"])] = ($TABLE != "" && JUSH != "sqlite" ? "ADD" : " ") . format_foreign_key(array(
						'table' => $foreign_keys[$field["type"]],
						'source' => array($field["field"]),
						'target' => array($type_field["field"]),
						'on_delete' => $field["on_delete"],
					), object_name("FOREIGN", trim($row["name"]), array($field["field"])));
				}
				$after = " AFTER " . idf_escape($field["field"]);
			} elseif ($field["orig"] != "") {
				$use_all_fields = true;
				$fields[] = array($field["orig"]);
			}
			if ($field["orig"] != "") {
				$orig_field = next($orig_fields);
				if (!$orig_field) {
					$after = "";
				}
			}
		}

		$partitioning = array();
		if (in_array($row["partition_by"], $partition_by)) {
			foreach ($row as $key => $val) {
				if (preg_match('~^partition~', $key)) {
					$partitioning[$key] = $val;
				}
			}
			foreach ($partitioning["partition_names"] as $key => $name) {
				if ($name == "") {
					unset($partitioning["partition_names"][$key]);
					unset($partitioning["partition_values"][$key]);
				}
			}
			$partitioning["partition_names"] = array_values($partitioning["partition_names"]);
			$partitioning["partition_values"] = array_values($partitioning["partition_values"]);
			if ($partitioning == $partitions_info) {
				$partitioning = array();
			}
		} elseif (preg_match("~partitioned~", $table_status["Create_options"])) {
			$partitioning = null;
		}

		$message = lang(204);
		if ($TABLE == "") {
			cookie("adminer_engine", $row["Engine"]);
			$message = lang(205);
		}
		$name = trim($row["name"]);

		$location = ME . (support("table") ? "table=" : "select=") . url_escape($name);
		$comment = ($row["Comment"] != $table_status["Comment"] ? $row["Comment"] : null);
		$engine = ($row["Engine"] && $row["Engine"] != $table_status["Engine"] ? $row["Engine"] : "");
		$result = alter_table(
			$TABLE,
			$name,
			(JUSH == "sqlite" && ($use_all_fields || $foreign || $comment !== null || $engine) ? $all_fields : $fields), // SQLite recreates the table
			$foreign,
			$comment,
			$engine,
			($row["Collation"] && $row["Collation"] != $table_status["Collation"] ? $row["Collation"] : ""),
			($row["Auto_increment"] != "" ? number($row["Auto_increment"]) : ""),
			$partitioning
		);
		// a driver performing the change outside queries() records nothing, so also require the form to carry no change
		if ($result && !Queries::$queries && $TABLE != "" && !$fields && !$foreign) {
			redirect($location); // nothing was changed
		}
		queries_redirect($location, $message, $result);
	}
}

$statement = ($TABLE != "" ? "alter" : "create");
page_header(($TABLE != "" ? lang(60) : lang(92)), $error, array("table" => $TABLE), h($TABLE), $not_found, doc_link(array(
	'sql' => "$statement-table.html",
	'mariadb' => ($TABLE != "" ? "$statement-table" : ""), // alter-table/ redirects to a search
	'pgsql' => "sql-$statement" . "table.html",
	'cockroach' => "$statement-table",
	'mssql' => "t-sql/statements/$statement-table-transact-sql",
	'sqlite' => "lang_{$statement}table.html",
	'oracle' => "sqlrf/" . strtoupper($statement) . "-TABLE.html",
)));

if (!$_POST) {
	$types = driver()->types();
	$row = array(
		"Engine" => $_COOKIE["adminer_engine"],
		"fields" => array(array("field" => "", "type" => (isset($types["int"]) ? "int" : (isset($types["integer"]) ? "integer" : "")), "on_update" => "")),
		"partition_names" => array(""),
	);

	if ($TABLE != "") {
		$row = $table_status;
		$row["name"] = $TABLE;
		$row["fields"] = array();
		if (!$_GET["auto_increment"]) { // don't prefill by original Auto_increment for the sake of performance and not reusing deleted ids
			$row["Auto_increment"] = "";
		}
		foreach ($orig_fields as $field) {
			if ($field["generated"]) {
				$field["default"] = ltrim($field["default"]);
			}
			$field["generated"] = $field["generated"] ?: (isset($field["default"]) ? ($field["default_sql"] ? "DEFAULT SQL" : "DEFAULT") : "");
			$row["fields"][] = $field;
		}

		if ($partition_by) {
			$row += $partitions_info;
			$row["partition_names"][] = "";
			$row["partition_values"][] = "";
		}
	}
}

$collations = flat_collations();
$engines = driver()->engines();
// case of engine may differ
foreach ($engines as $engine) {
	if (!strcasecmp($engine, $row["Engine"])) {
		$row["Engine"] = $engine;
		break;
	}
}

$max_columns = max_input_vars(13, 20); // 13 - the maximum number of inputs per column, 20 - the other inputs
if ($max_columns) {
	// the message is printed also if the number of columns is fine, JavaScript displays it after adding more columns
	$hidden = (count($row["fields"]) > $max_columns ? "" : " hidden");
	echo "<p" . ($hidden ? " id='max-fields' data-columns='$max_columns'" : "") . " class='error$hidden'>" . max_input_vars_error() . "\n";
}
?>

<form method="post" id="form">
<p>
<?php
if (support("columns") || $TABLE == "") {
	echo lang(206) . ": <input name='name'" . ($TABLE == "" && !$_POST ? " autofocus" : "") . " data-maxlength='64' value='" . h($row["name"]) . "' autocapitalize='off'>\n";
	echo (!$alterable ? h($table_status["Engine"]) . "\n" : ($engines
		? html_select("Engine", array("" => "(" . lang(207) . ")") + $engines, $row["Engine"], on('change', 'helpClose') . on_help_value()) . "\n"
		: ""
	));
	if ($collations) {
		echo "<datalist id='collations'>" . optionlist($collations) . "</datalist>\n";
		echo (preg_match("~sqlite|mssql~", JUSH) ? "" : "<input list='collations' name='Collation' value='" . h($row["Collation"]) . "' placeholder='(" . lang(133) . ")'>\n");
	}
	echo "<input type='submit' value='" . lang(24) . "'>\n";
}

if (support("columns") && $alterable) {
	echo "<div class='scrollable'>\n";
	echo "<table id='edit-fields' class='nowrap'>\n";
	edit_fields($row["fields"], $collations, "TABLE", $foreign_keys);
	echo "</table>\n";
	echo script("editFields();");
	echo "</div>\n<p>\n";
	echo lang(67) . ": <input type='number' name='Auto_increment' class='size' value='" . h($row["Auto_increment"]) . "'>\n";
	echo checkbox("defaults", 1, ($_POST ? $_POST["defaults"] : get_setting("defaults")), lang(208), on('click', 'columnShowClick', 6), "jsonly");
	$comments = ($_POST ? $_POST["comments"] : get_setting("comments"));
	if (support("comment")) {
		echo checkbox("comments", 1, $comments, lang(66), on('click', 'editingCommentsClick', true), "jsonly") . ' ';
		$attrs = " name='Comment' data-maxlength='" . (min_version(5.5) ? 2048 : 60) . "'" . ($comments ? "" : " class='hidden'");
		echo adminer()->commentInput('TABLE', $attrs, $row["Comment"]);
	}
	?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php } ?>

<?php if ($TABLE != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $TABLE)); ?>>
<?php } ?>
<?php
if ($partition_by && (JUSH == 'sql' || $TABLE == "")) {
	$partition_table = preg_match('~RANGE|LIST~', $row["partition_by"]);
	print_fieldset("partition", lang(210), $row["partition_by"]);
	echo "<p>" . html_select("partition_by", array_merge(array(""), $partition_by), $row["partition_by"], on('change', 'partitionByChange') . on_help_value('.', 'PARTITION BY $&')) . "\n";
	echo "(<input name='partition' value='" . h($row["partition"]) . "'>)\n";
	echo lang(211) . ": <input type='number' name='partitions' class='size" . ($partition_table || !$row["partition_by"] ? " hidden" : "") . "' value='" . h($row["partitions"]) . "'>\n";
	echo "<table id='partition-table'" . ($partition_table ? "" : " class='hidden'") . ">\n";
	echo "<thead><tr><th>" . lang(212) . "<th>" . lang(213) . "<tbody>\n";
	foreach ($row["partition_names"] as $key => $val) {
		echo '<tr>';
		echo '<td><input name="partition_names[]" value="' . h($val) . '" autocapitalize="off"'
			. ($key == count($row["partition_names"]) - 1 ? on('input', 'partitionNameChange') : '') . '>';
		echo '<td><input name="partition_values[]" value="' . h(idx($row["partition_values"], $key)) . '">';
	}
	echo "</table>\n</div></fieldset>\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["indexes"])) {
	?>
<?php
$TABLE = $_GET["indexes"];
$index_types = array("PRIMARY", "UNIQUE", "INDEX");
$table_status = table_status1($TABLE, true);
$index_algorithms = driver()->indexAlgorithms($table_status);
if (preg_match('~MyISAM|M?aria' . (min_version(5.6, '10.0.5') ? '|InnoDB' : '') . '~i', $table_status["Engine"])) {
	$index_types[] = "FULLTEXT";
}
if (preg_match('~MyISAM|M?aria' . (min_version(5.7, '10.2.2') ? '|InnoDB' : '') . '~i', $table_status["Engine"])) {
	$index_types[] = "SPATIAL";
}
if (min_version('', 11.7) && preg_match('~MyISAM|InnoDB~i', $table_status["Engine"])) {
	$index_types[] = "VECTOR";
}
$indexes = indexes($TABLE);
$fields = fields($TABLE);
$primary = array();
if (JUSH == "mongo") { // doesn't support primary key
	$primary = $indexes["_id_"];
	unset($index_types[0]);
	unset($indexes["_id_"]);
}
$row = $_POST;
if ($row) {
	save_settings(array("index_options" => $row["options"]));
}
if ($_POST && !$error && !$_POST["add"] && !$_POST["drop_col"]) {
	$alter = array();
	foreach ($row["indexes"] as $index) {
		$name = $index["name"];
		if (in_array($index["type"], $index_types)) {
			$columns = array();
			$lengths = array();
			$descs = array();
			$opclasses = array();
			$index_condition = (support("partial_indexes") ? $index["partial"] : "");
			$index_algorithm = (in_array($index["algorithm"], $index_algorithms) ? $index["algorithm"] : "");
			$set = array();
			ksort($index["columns"]);
			foreach ($index["columns"] as $key => $column) {
				if ($column != "") {
					$length = idx($index["lengths"], $key);
					$desc = idx($index["descs"], $key);
					$opclass = idx($index["opclasses"], $key);
					$set[] = ($fields[$column] ? idf_escape($column) : $column) . ($length ? "(" . (+$length) . ")" : "") . ($opclass != "" ? " " . idf_escape($opclass) : "") . ($desc ? " DESC" : "");
					$columns[] = $column;
					$lengths[] = ($length ?: null);
					$descs[] = $desc;
					$opclasses[] = "$opclass";
				}
			}

			$existing = $indexes[$name];
			if ($existing) {
				ksort($existing["columns"]);
				ksort($existing["lengths"]);
				ksort($existing["descs"]);
				if (
					$index["type"] == $existing["type"]
					&& array_values($existing["columns"]) === $columns
					&& (!$existing["lengths"] || array_values($existing["lengths"]) === $lengths)
					&& array_values($existing["descs"]) === $descs
					&& (!$existing["opclasses"] || array_values($existing["opclasses"]) === $opclasses)
					&& $existing["partial"] == $index_condition
					&& (!$index_algorithms || $existing["algorithm"] == $index_algorithm)
					&& !$existing["invalid"] // saving an invalid index recreates it
				) {
					// skip existing index
					unset($indexes[$name]);
					continue;
				}
			}
			if ($columns) {
				$alter[] = array($index["type"], $name, $set, $index_algorithm, $index_condition);
			}
		}
	}

	// drop removed indexes
	foreach ($indexes as $name => $existing) {
		$alter[] = array($existing["type"], $name, "DROP");
	}
	if (!$alter) {
		redirect(ME . "table=" . url_escape($TABLE));
	}
	queries_redirect(ME . "table=" . url_escape($TABLE), lang(214), alter_indexes($TABLE, $alter));
}

page_header(lang(161), $error, array("table" => $TABLE), h($TABLE), false, doc_link(array(
	'sql' => "create-index.html",
	'pgsql' => "sql-createindex.html",
	'cockroach' => "create-index",
	'mssql' => "t-sql/statements/create-index-transact-sql",
	'sqlite' => "lang_createindex.html",
	'oracle' => "sqlrf/CREATE-INDEX.html",
)));

$fields_keys = array_keys($fields);
if ($_POST["add"]) {
	foreach ($row["indexes"] as $key => $index) {
		if ($index["columns"][count($index["columns"])] != "") {
			$row["indexes"][$key]["columns"][] = "";
		}
	}
	$index = end($row["indexes"]);
	if ($index["type"] || array_filter($index["columns"], 'strlen')) {
		$row["indexes"][] = array("columns" => array(1 => ""));
	}
}
if (!$row) {
	foreach ($indexes as $key => $index) {
		$indexes[$key]["name"] = $key;
		$indexes[$key]["columns"][] = "";
	}
	$indexes[] = array("columns" => array(1 => ""));
	$row["indexes"] = $indexes;
}
$lengths = (JUSH == "sql" || JUSH == "mssql");
$opclasses = driver()->indexOpclasses();
$show_options = ($_POST ? $_POST["options"] : get_setting("index_options"));
$name_patterns = array();
foreach ($index_types as $type) {
	$name_patterns[$type] = str_replace("{table}", $TABLE, adminer()->namePattern($type));
}
?>

<form method="post">
<div class="scrollable">
<table class="nowrap odds">
<thead><tr>
<th id="label-type"><?php echo lang(215); ?>
<?php
$idxopts = " class='idxopts" . ($show_options ? "" : " hidden") . "'";
if ($index_algorithms) {
	echo "<th id='label-algorithm'$idxopts>" . lang(216) . doc_link(array(
		'sql' => 'create-index.html#create-index-storage-engine-index-types',
		'mariadb' => 'storage-engine-index-types/',
		'pgsql' => 'indexes-types.html',
		'cockroach' => 'create-index#parameters',
	));
}
?>
<th><input type="submit" hidden><?php
echo lang(217) . ($lengths ? "<span$idxopts> (" . lang(218) . ")</span>" : "");
if ($lengths || support("descidx")) {
	echo checkbox("options", 1, $show_options, lang(139), on('click', 'indexOptionsShow'), "jsonly") . "\n";
}
?>
<th id="label-name"><?php echo lang(219); ?>
<?php
if (support("partial_indexes")) {
	echo "<th id='label-condition'$idxopts>" . lang(220);
}
?>
<td><noscript><?php echo icon("plus", "add[0]", "+", lang(140)); ?></noscript>
<tbody>
<?php
if ($primary) {
	echo "<tr><td>PRIMARY<td>";
	foreach ($primary["columns"] as $key => $column) {
		echo select_input(" disabled", array_combine($fields_keys, $fields_keys), $column);
		echo "<label><input disabled type='checkbox'>" . lang(74) . "</label> ";
	}
	echo "<td><td>\n";
}
$j = 1;
foreach ($row["indexes"] as $index) {
	if (!$_POST["drop_col"] || $j != key($_POST["drop_col"])) {
		echo "<tr><td>" . html_select("indexes[$j][type]", array(-1 => "") + $index_types, $index["type"], on('change', 'indexesChangeType', $name_patterns), "label-type");

		if ($index_algorithms) {
			echo "<td$idxopts>" . html_select("indexes[$j][algorithm]", array_merge(array(""), $index_algorithms), $index['algorithm'], "", "label-algorithm");
		}

		echo "<td>";
		ksort($index["columns"]);
		$i = 1;
		foreach ($index["columns"] as $key => $column) {
			echo "<span>" . select_input(
				" name='indexes[$j][columns][$i]' title='" . lang(64) . "'"
					. on('change', 'indexesChangeColumn', $name_patterns),
				($fields && ($column == "" || $fields[$column]) ? array_combine($fields_keys, $fields_keys) : array()),
				$column
			);
			echo " <span$idxopts>";
			echo ($lengths ? "<input type='number' name='indexes[$j][lengths][$i]' class='size' value='" . h(idx($index["lengths"], $key)) . "' title='" . lang(138) . "'>" : "");
			if ($opclasses) {
				$opclass = idx($index["opclasses"], $key);
				echo html_select(
					"indexes[$j][opclasses][$i]",
					array("" => "(" . lang(221) . ")") + array_combine($opclasses, $opclasses) + ($opclass != "" ? array($opclass => $opclass) : array()),
					$opclass
				);
				echo doc_link(array('pgsql' => 'indexes-opclass.html'));
			}
			echo (support("descidx") ? checkbox("indexes[$j][descs][$i]", 1, idx($index["descs"], $key), lang(74)) : "");
			echo "<br>";
			echo "</span></span>";
			$i++;
		}

		echo "<td><input name='indexes[$j][name]' value='" . h($index["name"]) . "' autocapitalize='off' aria-labelledby='label-name'>\n";
		if (support("partial_indexes")) {
			echo "<td$idxopts><input name='indexes[$j][partial]' value='" . h($index["partial"]) . "' autocapitalize='off' aria-labelledby='label-condition'>\n";
		}
		echo "<td>" . icon("cross", "drop_col[$j]", "x", lang(142), on('click', 'editingRemoveRow', 'indexes$1[type]'));
		echo (idx($indexes[$index["name"]], "invalid") ? " <span class='error'>INVALID</span>" : ""); // rows from $_POST don't carry the flag
		echo "\n";
	}
	$j++;
}
?>
</table>
</div>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if (support("concurrent_indexes")) {
	echo checkbox("concurrently", 1, $_POST["concurrently"], "concurrently") . doc_link(array('pgsql' => 'sql-createindex.html#SQL-CREATEINDEX-CONCURRENTLY')) . "\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["database"])) {
	?>
<?php
$row = $_POST;

if ($_POST && !$error && !$_POST["add"]) {
	$name = trim($row["name"]);
	if ($_POST["drop"]) {
		$_GET["db"] = ""; // to save in global history
		queries_redirect(remove_from_uri("db|database"), lang(222), drop_databases(array(DB)));
	} elseif ($name !== DB) {
		// create or rename database
		if (DB != "") {
			$_GET["db"] = $name;
			queries_redirect(preg_replace('~&db=[^&]*~', '', ME) . "db=" . url_escape($name), lang(223), rename_database($name, (string) $row["collation"]));
		} else {
			$databases = explode("\n", str_replace("\r", "", $name));
			$success = true;
			$last = "";
			foreach ($databases as $db) {
				if (count($databases) == 1 || $db != "") { // ignore empty lines but always try to create single database
					if (!create_database($db, (string) $row["collation"])) {
						$success = false;
					}
					$last = $db;
				}
			}
			restart_session();
			set_session("dbs", null);
			queries_redirect(preg_replace('~&db=[^&]*~', '', ME) . "db=" . url_escape($last), lang(224), $success);
		}
	} else {
		// alter database
		if (!$row["collation"]) {
			redirect(substr(ME, 0, -1));
		}
		query_redirect(
			"ALTER DATABASE " . idf_escape($name) . (preg_match('~^[a-z0-9_]+$~i', $row["collation"]) ? " COLLATE $row[collation]" : ""),
			substr(ME, 0, -1),
			lang(225)
		);
	}
}

$statement = (DB != "" ? "alter" : "create");
page_header(DB != "" ? lang(82) : lang(146), $error, array(), h(DB), false, doc_link(array(
	'sql' => "$statement-database.html",
	'mariadb' => (DB != "" ? "" : "$statement-database"), // create-database/ redirects to a search
	'pgsql' => "sql-$statement" . "database.html",
	'cockroach' => "$statement-database",
	'mssql' => "t-sql/statements/$statement-database-transact-sql",
	'oracle' => "sqlrf/" . strtoupper($statement) . "-USER.html", // a database is a user
)));

$collations = collations();
$name = DB;
if ($_POST) {
	$name = $row["name"];
} elseif (DB != "") {
	$row["collation"] = db_collation(DB, $collations);
} elseif (JUSH == "sql") {
	// propose database name with limited privileges
	foreach (get_vals("SHOW GRANTS") as $grant) {
		if (preg_match('~ ON (`(([^\\\\`]|``|\\\\.)*)%`\.\*)?~', $grant, $match) && $match[1]) {
			$name = stripcslashes(idf_unescape("`$match[2]`"));
			break;
		}
	}
}
?>

<form method="post">
<p>
<?php
echo ($_POST["add"] || strpos($name, "\n")
	? "<textarea autofocus name='name' rows='10' cols='40'>\n" . h($name) . '</textarea><br>' // \n to preserve the leading newline
	: '<input name="name" autofocus value="' . h($name) . '" data-maxlength="64" autocapitalize="off">'
) . "\n";
echo ($collations ? "<datalist id='collations'>" . optionlist(flat_collations()) . "</datalist>"
	. "<input list='collations' name='collation' value='" . h($row["collation"]) . "' placeholder='(" . lang(133) . ")'>" . doc_link(array(
	'sql' => "charset-charsets.html",
	'mariadb' => "supported-character-sets-and-collations/",
	'mssql' => "relational-databases/system-functions/sys-fn-helpcollations-transact-sql",
)) : "") . "\n";
?>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if (DB != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, DB)) . ">\n";
} elseif (!$_POST["add"] && $_GET["db"] == "") {
	echo icon("plus", "add[0]", "+", lang(140)) . "\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["scheme"])) {
	?>
<?php
$row = $_POST;
$comment = (support("comment") && $_GET["ns"] != "" ? schema_comment($_GET["ns"]) : "");

if ($_POST && !$error) {
	$link = preg_replace('~&ns=[^&]*~', '', ME) . "ns=";
	if ($_POST["drop"]) {
		query_redirect("DROP SCHEMA " . idf_escape($_GET["ns"]), $link, lang(226));
	} else {
		$name = trim($row["name"]);
		$link .= url_escape($name);
		$new_comment = (support("comment") ? $row["comment"] : $comment);
		$result = true;
		$message = lang(227);
		if ($_GET["ns"] == "") {
			$result = queries("CREATE SCHEMA " . idf_escape($name));
			$message = lang(228);
		} elseif ($_GET["ns"] != $name) {
			$result = queries("ALTER SCHEMA " . idf_escape($_GET["ns"]) . " RENAME TO " . idf_escape($name)); //! sp_rename in MS SQL
		} elseif ($new_comment === $comment) {
			redirect($link);
		}
		if ($result && $new_comment !== $comment) {
			$result = set_schema_comment($name, $new_comment);
		}
		queries_redirect($link, $message, $result);
	}
}

$statement = ($_GET["ns"] != "" ? "alter" : "create");
page_header($_GET["ns"] != "" ? lang(83) : lang(84), $error, array(), "", false, doc_link(array(
	'pgsql' => "sql-$statement" . "schema.html",
	'cockroach' => "$statement-schema",
	'mssql' => "t-sql/statements/create-schema-transact-sql", // ALTER SCHEMA only transfers objects
)));

if (!$row) {
	$row["name"] = $_GET["ns"];
	$row["comment"] = $comment;
}
?>

<form method="post">
<p><input name="name" autofocus value="<?php echo h($row["name"]); ?>" autocapitalize="off">
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if ($_GET["ns"] != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, $_GET["ns"])) . ">\n";
}
echo (support("comment") ? "<p>" . lang(66) . ": " . adminer()->commentInput('SCHEMA', " name='comment'", $row["comment"]) . "\n" : "");
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["call"])) {
	?>
<?php
$PROCEDURE = ($_GET["name"] ?: $_GET["call"]);
$routine_type = (isset($_GET["callf"]) ? "FUNCTION" : "PROCEDURE");
$routine = routine($_GET["call"], $routine_type);
$is_trigger = (idx($routine["returns"], "type") == "trigger"); // PostgreSQL calls a trigger function only from a trigger

page_header(($is_trigger ? lang(169) : lang(229)) . ": " . h($PROCEDURE), $error, "#routines", "", !$routine, (isset($_GET["callf"]) ? "" : doc_link(array( // a function is called by SELECT
	'sql' => "call.html",
	'pgsql' => "sql-call.html",
	'cockroach' => "call",
	'mssql' => "t-sql/language-elements/execute-transact-sql",
))));

$in = array();
$out = array();
foreach ($routine["fields"] as $i => $field) {
	if (substr($field["inout"], -3) == "OUT" && JUSH == 'sql') {
		$out[$i] = "@" . idf_escape($field["field"]) . " AS " . idf_escape($field["field"]);
	}
	if (!$field["inout"] || preg_match('~^(IN|OUTPUT)~', $field["inout"])) { // T-SQL accepts a constant for an OUTPUT parameter, it only doesn't return the value
		$in[] = $i;
	}
}

if (!$error && $_POST) {
	$call = array();
	foreach ($routine["fields"] as $key => $field) {
		$val = "";
		if (in_array($key, $in)) {
			$val = process_input($field);
			if ($val === false) {
				$val = "''";
			}
			if (isset($out[$key])) {
				connection()->query("SET @" . idf_escape($field["field"]) . " = $val");
			}
		}
		if (isset($out[$key])) {
			$call[] = "@" . idf_escape($field["field"]);
		} elseif (in_array($key, $in)) {
			$call[] = $val;
		}
	}

	$args = implode(", ", $call);
	$query = (isset($_GET["callf"]) || JUSH != "mssql"
		? (isset($_GET["callf"]) ? "SELECT " : "CALL ") . (idx($routine["returns"], "type") == "record" ? "* FROM " : "") . table($PROCEDURE) . "($args)"
		: "EXEC " . table($PROCEDURE) . ($args != "" ? " $args" : "") // T-SQL calls a procedure by EXEC without parentheses
	);
	$start = microtime(true);
	$result = connection()->multi_query($query);
	$affected = connection()->affected_rows; // getting warnings overwrites this
	echo adminer()->selectQuery($query, $start, !$result);

	if (!$result) {
		echo "<p class='error'>" . adminer()->error() . "\n";
	} else {
		$connection2 = connect();
		if ($connection2) {
			$connection2->select_db(DB);
		}

		do {
			$result = connection()->store_result();
			if (is_object($result)) {
				print_select_result($result, $connection2);
			} elseif (connection()->error) {
				echo "<p class='error'>" . adminer()->error() . "\n";
			} else {
				echo "<p class='message'>" . lang(230, $affected)
					. " <span class='time'>" . @date("H:i:s") . "</span>\n" // @ - time zone may be not set
				;
			}
		} while (connection()->next_result());

		if ($out) {
			print_select_result(connection()->query("SELECT " . implode(", ", $out)));
		}
	}
}

if ($is_trigger) {
	$triggers = driver()->routineTriggers($_GET["call"]);
	if ($triggers) {
		echo "<table>\n";
		foreach ($triggers as $i => $row) {
			$id = "trigger-$i";
			$link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($row["ns"]), ME);
			echo "<tr><th id='$id'>" . h($row["trigger"])
				. "<td><a href='" . h($link . "table=" . url_escape($row["table"]) . "#triggers") . "'>"
				. ($row["ns"] != $_GET["ns"] ? "<b>" . h($row["ns"]) . "</b>." : "") . h($row["table"]) . "</a>"
				. "<td class='hover'><a href='" . h($link . "trigger=" . url_escape($row["table"]) . "&name=" . url_escape($row["trigger"])) . "'"
				. " id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . "</a>\n"
			;
		}
		echo "</table>\n";
	}

} else {
?>
<form method="post">
<?php
if ($in) {
	echo "<table class='layout'>\n";
	foreach ($in as $key) {
		$field = $routine["fields"][$key];
		$name = $field["field"];
		echo "<tr><th id='label-field-$key'>" . adminer()->fieldName($field);
		$value = idx($_POST["fields"], $name);
		$function = idx($_POST["function"], $name, "");
		if ($value != "") {
			if ($field["type"] == "set") {
				$value = implode(",", $value);
			}
		}
		$default = $field["default"];
		if (!$_POST && $default != "") { // the default is an SQL expression, a literal is offered as a value
			$cast = '(:::?[\w ]+)?'; // ::type - PostgreSQL, :::type - CockroachDB
			if (preg_match("~^N?('(?:[^'\\\\]|'')*')$cast\$~", $default, $match)) { // a backslash may escape in MySQL
				$value = idf_unescape($match[1]);
			} elseif (preg_match("~^([-+]?[\\d.]+)$cast\$~", $default, $match)) {
				$value = $match[1];
			} elseif (preg_match("~^NULL$cast\$~i", $default)) {
				$function = "NULL";
			} else {
				$value = $default;
				$function = "SQL";
			}
		}
		input($field, $value, $function, false, false, "label-field-$key"); // param name can be empty
		echo "\n";
	}
	echo "</table>\n";
}
?>
<p>
<input type='submit' value='<?php echo lang(229); ?>'>
<?php echo input_token(); ?>
</form>
<?php } ?>

<?php echo adminer()->commentValue($routine_type, $routine['comment']); ?>
<?php
} elseif (isset($_GET["foreign"])) {
	?>
<?php
$TABLE = $_GET["foreign"];
$name = $_GET["name"];
$row = $_POST;

if ($_POST && !$error && !$_POST["add"] && !$_POST["change"] && !$_POST["change-js"]) {
	if (!$_POST["drop"]) {
		$row["source"] = array_filter($row["source"], 'strlen');
		ksort($row["source"]); // enforce input order
		$target = array();
		foreach ($row["source"] as $key => $val) {
			$target[$key] = $row["target"][$key];
		}
		$row["target"] = $target;
	}

	$begin = false;
	if (JUSH == "sqlite") {
		$result = recreate_table($TABLE, $TABLE, array(), array(), array(" $name" => ($row["drop"] ? "" : " " . format_foreign_key($row))));
	} else {
		$constraint = $row["constraint"];
		$alter = "ALTER TABLE " . table($TABLE);
		$drop = "$alter DROP " . (JUSH == "sql" ? "FOREIGN KEY " : "CONSTRAINT ") . idf_escape($name ?: '');
		if ($row["drop"]) {
			$result = queries($drop);
		} else {
			$add = " ADD" . format_foreign_key($row, $constraint);
			if ($name == "") {
				$result = queries($alter . $add);
			} elseif (JUSH == "pgsql" || (JUSH == "sql" && $constraint != $name)) {
				// one statement keeps the original key if creating the new one fails; MySQL can't reuse its name in it
				$result = queries("$drop,$add");
			} else {
				$begin = support("transaction_ddl") && driver()->begin();
				// without a transaction, a failed attempt may have dropped the original key already
				$result = ($begin || idx(foreign_keys($TABLE), $name) ? queries($drop) : true)
					&& queries($alter . $add)
					&& (!$begin || driver()->commit())
				;
			}
		}
	}
	queries_redirect(
		ME . "table=" . url_escape($TABLE),
		($row["drop"] ? lang(231) : ($name != "" ? lang(232) : lang(233))),
		$result
	);
	if ($begin) {
		driver()->rollback(); // after queries_redirect() to not overwrite error
	}
	if (!$row["drop"]) {
		$error = lang(234); //! no partitioning
	}
}

$not_found = false;
if (!$_POST && $name != "") {
	$foreign_keys = foreign_keys($TABLE);
	$row = idx($foreign_keys, $name, array());
	$not_found = !$row;
}
$name_pattern = str_replace("{table}", $TABLE, adminer()->namePattern("FOREIGN"));
$name_re = "^" . str_replace('\{columns\}', '.*', preg_quote($name_pattern)) . "$";

page_header(
	($name != "" ? lang(235) : lang(166)),
	$error,
	array("table" => $TABLE),
	h($name != "" ? $name : $TABLE),
	$not_found,
	doc_link(array(
		'sql' => "innodb-foreign-key-constraints.html",
		'mariadb' => "foreign-keys/",
		'pgsql' => "sql-createtable.html#SQL-CREATETABLE-PARMS-REFERENCES",
		'cockroach' => "foreign-key",
		'mssql' => "t-sql/statements/create-table-transact-sql",
		'oracle' => "sqlrf/constraint.html",
	))
);

if ($_POST) {
	ksort($row["source"]);
	if ($_POST["change"] || $_POST["change-js"]) {
		$row["target"] = array();
	} else {
		$row["source"][] = "";
	}
} elseif ($name != "") {
	$row["source"][] = "";
	$row["constraint"] = $name;
} else {
	$row["table"] = $TABLE;
	$row["source"] = array("");
	$row["constraint"] = str_replace("{columns}", "", $name_pattern);
}
?>

<form method="post">
<?php
$source = array_keys(fields($TABLE)); //! no text and blob
if ($row["db"] != "") {
	connection()->select_db($row["db"]);
}
$orig_schema = null;
if ($row["ns"] != "") {
	$orig_schema = get_schema();
	set_schema($row["ns"]);
}
$referencable = array_keys(array_filter(table_status('', true), function (array $table_status): bool {
	return !$table_status["dependent"] && fk_support($table_status);
}));
$target = array_keys(fields(in_array($row["table"], $referencable) ? $row["table"] : reset($referencable)));
$attrs = on('change', 'foreignChange');
echo "<p><label>" . lang(236) . ": " . html_select("table", $referencable, $row["table"], $attrs) . "</label>\n";
if (support("scheme")) {
	$ns = ($row["ns"] != "" ? $row["ns"] : $_GET["ns"]);
	$schemas = array_filter(adminer()->schemas(), function ($schema) use ($ns) {
		return !driver()->isSystem(DB, $schema) || $schema == $ns || $schema == $_GET["ns"];
	});
	echo "<label>" . lang(16) . ": " . html_select("ns", $schemas, $ns, $attrs) . "</label>";
	if ($orig_schema !== null) {
		set_schema($orig_schema);
	}
} elseif (JUSH != "sqlite") {
	$selected = ($row["db"] != "" ? $row["db"] : DB);
	$dbs = array();
	foreach (adminer()->databases() as $db) {
		if (!driver()->isSystem($db) || $db == $selected || $db == DB) {
			$dbs[] = $db;
		}
	}
	echo "<label>" . lang(98) . ": " . html_select("db", $dbs, $selected, $attrs) . "</label>";
}
if ($row["db"] != "") {
	connection()->select_db(DB);
}
echo input_hidden("change-js");
?>
<noscript><p><input type='submit' name='change' value='<?php echo lang(237); ?>'></noscript>
<table<?php echo on('change', 'foreignName', $name_re, $name_pattern); ?>>
<thead><tr><th id="label-source"><?php echo lang(163); ?><th id="label-target"><?php echo lang(164); ?><tbody>
<?php
$j = 0;
foreach ($row["source"] as $key => $val) {
	echo "<tr>";
	echo "<td>" . html_select("source[" . (+$key) . "]", array(-1 => "") + $source, $val, ($j == count($row["source"]) - 1 ? on('change', 'foreignAddRow') : ""), "label-source");
	echo "<td>" . html_select("target[" . (+$key) . "]", $target, idx($row["target"], $key), "", "label-target");
	$j++;
}
?>
</table>
<p>
<label><?php echo lang(135); ?>: <?php echo html_select("on_delete", array(-1 => "") + explode("|", driver()->onActions), $row["on_delete"]); ?></label>
<label><?php echo lang(134); ?>: <?php echo html_select("on_update", array(-1 => "") + explode("|", driver()->onActions), $row["on_update"]); ?></label>
<?php echo (support("deferrable") ? html_select("deferrable", array('NOT DEFERRABLE', 'DEFERRABLE', 'DEFERRABLE INITIALLY DEFERRED'), $row["deferrable"]) : ''); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<noscript><p><input type='submit' name='add' value='<?php echo lang(238); ?>'></noscript>
<?php if ($name != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $name)); ?>>
<?php } ?>
<?php
if (JUSH != "sqlite") {
	// expand the fieldset only if the name was typed
	print_fieldset("options", lang(139), $row["constraint"] != $name && !preg_match("($name_re)", $row["constraint"]));
	echo "<label>" . lang(219) . ": <input name='constraint' value='" . h($row["constraint"]) . "' autocapitalize='off'></label>\n";
	echo "</div></fieldset>\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["view"])) {
	?>
<?php
$TABLE = $_GET["view"];
$row = $_POST;
$orig_type = "VIEW";
if (JUSH == "pgsql" && $TABLE != "") {
	$status = table_status1($TABLE);
	$orig_type = strtoupper($status["Engine"]);
}

if ($_POST && !$error) {
	$name = trim($row["name"]);
	$as = " AS\n$row[select]";
	$location = ME . "table=" . url_escape($name);
	$message = lang(239);

	$type = ($_POST["materialized"] ? "MATERIALIZED VIEW" : "VIEW");

	if (!$_POST["drop"] && $TABLE == $name && JUSH != "sqlite" && $type == "VIEW" && $orig_type == "VIEW") {
		query_redirect((JUSH == "mssql" ? "ALTER" : "CREATE OR REPLACE") . " VIEW " . table($name) . $as, $location, $message);
	} else {
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"DROP $orig_type " . table($TABLE),
			"CREATE $type " . table($name) . $as,
			"DROP $type " . table($name),
			"CREATE $type " . table($temp_name) . $as,
			"DROP $type " . table($temp_name),
			($_POST["drop"] ? substr(ME, 0, -1) : $location),
			lang(240),
			$message,
			lang(241),
			$TABLE,
			$name
		);
	}
}

$not_found = false;
if (!$_POST && $TABLE != "") {
	$row = view($TABLE);
	$not_found = !$row["select"]; // an existing view always has a definition
	$row["name"] = $TABLE;
	$row["materialized"] = ($orig_type != "VIEW");
	if (!$error) {
		$error = adminer()->error();
	}
}

page_header(
	($TABLE != "" ? lang(59) : lang(93)),
	$error,
	array("table" => $TABLE),
	h($TABLE),
	$not_found,
	doc_link(array(
		'sql' => "create-view.html",
		'pgsql' => "sql-createview.html",
		'cockroach' => "create-view",
		'mssql' => "t-sql/statements/create-view-transact-sql",
		'sqlite' => "lang_createview.html",
		'oracle' => "sqlrf/CREATE-VIEW.html",
	))
);
?>

<form method="post">
<p><?php echo lang(219); ?>: <input name="name" value="<?php echo h($row["name"]); ?>" data-maxlength="64" autocapitalize="off">
<?php echo (support("materializedview") ? " " . checkbox("materialized", 1, $row["materialized"], lang(157)) : ""); ?>
<p><?php textarea("select", $row["select"]); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($TABLE != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $TABLE)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["event"])) {
	?>
<?php
$EVENT = $_GET["event"];
$intervals = array("YEAR", "QUARTER", "MONTH", "DAY", "HOUR", "MINUTE", "WEEK", "SECOND", "YEAR_MONTH", "DAY_HOUR", "DAY_MINUTE", "DAY_SECOND", "HOUR_MINUTE", "HOUR_SECOND", "MINUTE_SECOND");
$statuses = array("ENABLED" => "ENABLE", "DISABLED" => "DISABLE", "SLAVESIDE_DISABLED" => "DISABLE ON SLAVE");
$row = $_POST;

if ($_POST && !$error) {
	if ($_POST["drop"]) {
		query_redirect("DROP EVENT " . idf_escape($EVENT), substr(ME, 0, -1), lang(242));
	} elseif (in_array($row["INTERVAL_FIELD"], $intervals) && isset($statuses[$row["STATUS"]])) {
		$schedule = "\nON SCHEDULE " . ($row["INTERVAL_VALUE"]
			? "EVERY " . q($row["INTERVAL_VALUE"]) . " $row[INTERVAL_FIELD]"
			. ($row["STARTS"] ? " STARTS " . q($row["STARTS"]) : "")
			. ($row["ENDS"] ? " ENDS " . q($row["ENDS"]) : "") //! ALTER EVENT doesn't drop ENDS - MySQL bug #39173
			: "AT " . q($row["STARTS"])
			) . " ON COMPLETION" . ($row["ON_COMPLETION"] ? "" : " NOT") . " PRESERVE"
		;

		queries_redirect(
			substr(ME, 0, -1),
			($EVENT != "" ? lang(243) : lang(244)),
			queries(
				($EVENT != ""
				? "ALTER EVENT " . idf_escape($EVENT) . $schedule . ($EVENT != $row["EVENT_NAME"] ? "\nRENAME TO " . idf_escape($row["EVENT_NAME"]) : "")
				: "CREATE EVENT " . idf_escape($row["EVENT_NAME"]) . $schedule
				) . "\n" . $statuses[$row["STATUS"]] . " COMMENT " . q($row["EVENT_COMMENT"])
				. rtrim(" DO\n$row[EVENT_DEFINITION]", ";") . ";"
			)
		);
	}
}

$not_found = false;
if (!$row && $EVENT != "") {
	$rows = get_rows("SELECT * FROM information_schema.EVENTS WHERE EVENT_SCHEMA = " . q(DB) . " AND EVENT_NAME = " . q($EVENT));
	$not_found = !$rows;
	$row = reset($rows);
}

page_header(
	($EVENT != "" ? lang(245) . ": " . h($EVENT) : lang(246)),
	$error,
	"#events",
	"",
	$not_found,
	doc_link(array('sql' => "create-event.html"))
);
?>

<form method="post">
<table class="layout">
<tr><th><?php echo lang(219); ?><td><input name="EVENT_NAME" value="<?php echo h($row["EVENT_NAME"]); ?>" data-maxlength="64" autocapitalize="off">
<tr><th title="datetime"><?php echo lang(247); ?><td><input name="STARTS" value="<?php echo h("$row[EXECUTE_AT]$row[STARTS]"); ?>">
<tr><th title="datetime"><?php echo lang(248); ?><td><input name="ENDS" value="<?php echo h($row["ENDS"]); ?>">
<tr><th><?php echo lang(249); ?>
<td><input type="number" name="INTERVAL_VALUE" value="<?php echo h($row["INTERVAL_VALUE"]); ?>" class="size"> <?php echo html_select("INTERVAL_FIELD", $intervals, $row["INTERVAL_FIELD"]); ?>
<tr><th><?php echo lang(97); ?><td><?php echo html_select("STATUS", $statuses, $row["STATUS"]); ?>
<tr><th><?php echo lang(66); ?><td><input name="EVENT_COMMENT" value="<?php echo h($row["EVENT_COMMENT"]); ?>" data-maxlength="64">
<tr><th><td><?php echo checkbox("ON_COMPLETION", "PRESERVE", $row["ON_COMPLETION"] == "PRESERVE", lang(250)); ?>
</table>
<p><?php textarea("EVENT_DEFINITION", $row["EVENT_DEFINITION"]); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($EVENT != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $EVENT)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["procedure"])) {
	?>
<?php
$PROCEDURE = ($_GET["name"] ?: $_GET["procedure"]);
$routine = (isset($_GET["function"]) ? "FUNCTION" : "PROCEDURE");
$row = $_POST;
$row["fields"] = (array) $row["fields"];

if ($_POST && !process_fields($row["fields"]) && !$error) {
	foreach ($row["fields"] as $key => $field) {
		if ($field["field"] == "") {
			unset($row["fields"][$key]);
		}
	}

	$old_routine = routine($_GET["procedure"], $routine);
	$old_id = ($old_routine ? routine_id($PROCEDURE, $old_routine) : ""); // there's no old routine when creating one
	$new_id = routine_id($row["name"], $row);
	$create = create_routine($routine, $row);
	$location = substr(ME, 0, -1);
	$message = lang(251);
	$fields = $row["fields"];
	ksort($fields); // the same order as in create_routine()
	$fields = array_values($fields);
	$removed_default = false; // PostgreSQL can't remove a parameter default by OR REPLACE
	if (JUSH == "pgsql" && $old_routine) {
		foreach ($old_routine["fields"] as $i => $field) {
			if ($field["default"] != "" && $fields[$i]["default"] == "") {
				$removed_default = true;
				break;
			}
		}
	}

	if (!$_POST["drop"] && $old_id == $new_id && !$removed_default && connection()->flavor != "mysql") {
		queries_redirect($location, $message, queries(substr_replace($create, (JUSH == "mssql" ? ' OR ALTER' : ' OR REPLACE'), 6, 0))); // 6 - strlen('CREATE')
	} else {
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"DROP $routine $old_id",
			$create,
			"DROP $routine $new_id",
			create_routine($routine, array("name" => $temp_name) + $row),
			"DROP $routine " . routine_id($temp_name, $row),
			$location,
			lang(252),
			$message,
			lang(253),
			$PROCEDURE,
			$row["name"]
		);
	}
}

$not_found = false;
if (!$_POST && $PROCEDURE != "") {
	$row = routine($_GET["procedure"], $routine);
	$not_found = !$row;
	$row["name"] = $PROCEDURE;
}

$routine_lower = strtolower($routine);
page_header(
	($PROCEDURE != ""
		? (isset($_GET["function"]) ? lang(170) : lang(254)) . ": " . h($PROCEDURE)
		: (isset($_GET["function"]) ? lang(255) : lang(256))
	),
	$error,
	"#routines",
	"",
	$not_found,
	doc_link(array(
		'sql' => "create-procedure.html", // the same page documents CREATE FUNCTION
		'mariadb' => "create-$routine_lower/",
		'pgsql' => "sql-create$routine_lower.html",
		'cockroach' => "create-$routine_lower",
		'mssql' => "t-sql/statements/create-$routine_lower-transact-sql",
	))
);

if (!$_POST && $PROCEDURE == "") {
	$row["language"] = "sql";
}

$collations = (JUSH == "sql" ? flat_collations() : array()); // other drivers don't support collation in routine parameters
$routine_languages = routine_languages();
echo ($collations ? "<datalist id='collations'>" . optionlist($collations) . "</datalist>" : "");
?>

<form method="post" id="form">
<p><?php echo lang(219); ?>: <input name="name" value="<?php echo h($row["name"]); ?>" data-maxlength="64" autocapitalize="off">
<?php echo ($routine_languages ? "<label>" . lang(30) . ": "
	. html_select("language", array_keys($routine_languages), $row["language"], on('change', 'routineLanguage', $routine_languages))
	. "</label>\n" : ""); ?>
<input type='submit' value='<?php echo lang(24); ?>'>
<div class="scrollable">
<table id="edit-fields" class="nowrap">
<?php
edit_fields($row["fields"], $collations, $routine);
if (isset($_GET["function"])) {
	echo "<tr><td>" . lang(257);
	edit_type("returns", (array) $row["returns"], $collations, array(), (JUSH == "pgsql" ? array("void", "trigger") : array()));
}
?>
</table>
<?php echo script("editFields();"); ?>
</div>
<p><?php textarea("definition", $row["definition"], 20, 80, ($routine_languages[$row["language"]] ?: JUSH)); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($PROCEDURE != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $PROCEDURE)); ?>>
<?php } ?>
<?php
$routine_options = routine_options($routine);
if ($routine_options) {
	$options_visible = false;
	foreach ($routine_options as $key => $values) {
		$default = ($values ? reset($values) : "");
		$row["options"][$key] = idx($row["options"], $key, $default);
		if ($row["options"][$key] != $default) {
			$options_visible = true; // expand the fieldset only if the routine has a non-default characteristic
		}
	}
	print_fieldset("options", lang(139), $options_visible);
	echo "<table class='layout'>\n";
	foreach ($routine_options as $key => $values) {
		$label = "label-option-$key";
		$title = str_replace("_", " ", $key);
		$select = array();
		foreach ($values as $value) {
			$select[$value] = (strpos($value, "$title ") === 0 ? substr($value, strlen($title) + 1) : $value); // don't repeat the header in the options, e.g. SQL SECURITY: DEFINER
		}
		echo "<tr><th id='$label'>$title<td>" . ($select
			? html_select("options[$key]", $select, $row["options"][$key], "", $label)
			: "<input name='options[$key]' value='" . h($row["options"][$key]) . "' aria-labelledby='$label' autocapitalize='off'>"
		) . "\n";
	}
	echo "</table>\n</div></fieldset>\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["sequence"])) {
	?>
<?php
$SEQUENCE = $_GET["sequence"];
$row = $_POST;

if ($_POST && !$error) {
	$link = substr(ME, 0, -1);
	$name = trim($row["name"]);
	if ($_POST["drop"]) {
		query_redirect("DROP SEQUENCE " . idf_escape($SEQUENCE), $link, lang(258));
	} elseif ($SEQUENCE == "") {
		query_redirect("CREATE SEQUENCE " . idf_escape($name), $link, lang(259));
	} elseif ($SEQUENCE != $name) {
		query_redirect("ALTER SEQUENCE " . idf_escape($SEQUENCE) . " RENAME TO " . idf_escape($name), $link, lang(260));
	} else {
		redirect($link);
	}
}

// not information_schema.sequences which omits the sequences of identity columns, the same as in db.inc.php
$not_found = (!$_POST && $SEQUENCE != ""
	&& !get_val("SELECT relname FROM pg_class WHERE relkind = 'S' AND relnamespace = " . driver()->nsOid . " AND relname = " . q($SEQUENCE))
);

page_header(
	($SEQUENCE != "" ? lang(261) . ": " . h($SEQUENCE) : lang(262)),
	$error,
	"#sequences",
	"",
	$not_found,
	doc_link(array(
		'pgsql' => "sql-createsequence.html",
		'cockroach' => "create-sequence",
	))
);

if (!$row) {
	$row["name"] = $SEQUENCE;
}
?>

<form method="post">
<p><input name="name" value="<?php echo h($row["name"]); ?>" autocapitalize="off">
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if ($SEQUENCE != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, $SEQUENCE)) . ">\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["type"])) {
	?>
<?php
/** Get values of AS ENUM (...)
* @return ?list<string> SQL literals, null if the definition is not an enum
*/
function enum_values(string $definition): ?array {
	$value = "'(?:[^']|'')*'"; // a value can't contain an unescaped apostrophe so it's safe to use it in a query
	if (!preg_match('~^AS\s+ENUM\s*\(\s*(' . $value . '(?:\s*,\s*' . $value . ')*)\s*\)$~i', $definition, $match)) {
		return null;
	}
	preg_match_all('~' . $value . '~', $match[1], $matches);
	return $matches[0];
}

/** Get queries adding values to an enum type
* @return ?list<string> null if the definitions differ by anything else than added values
*/
function add_enum_values(string $type, string $old, string $new): ?array {
	$old_values = enum_values($old);
	$new_values = enum_values($new);
	if ($old_values === null || $new_values === null) {
		return null;
	}
	$return = array();
	$i = 0; // number of original values matched so far
	foreach ($new_values as $value) {
		if ($value === idx($old_values, $i)) {
			$i++;
		} else {
			// ALTER TYPE ADD VALUE can't run inside a transaction before PostgreSQL 12, queries() doesn't start one
			$return[] = "ALTER TYPE " . idf_escape($type) . " ADD VALUE $value"
				. ($i < count($old_values) ? " BEFORE " . $old_values[$i] : "");
		}
	}
	return ($i == count($old_values) ? $return : null); // a value was renamed, removed or reordered
}

$TYPE = $_GET["type"];
$row = $_POST;
// types(true) is the list used for the links to this page in table structure
$type_id = ($TYPE != "" ? array_search($TYPE, types(true)) : 0);
$type = ($type_id ? type_definition(+$type_id) : array()); // 0 - the type is being created, false - it doesn't exist
$object = ($type["kind"] == 'd' ? "DOMAIN" : "TYPE"); // domains are created, altered and dropped as DOMAIN

if ($_POST && !$error) {
	$link = substr(ME, 0, -1);
	$name = trim($row["name"]);
	$as = trim(str_replace("\r", "", $row["as"])); // the browser sends CRLF in <textarea>, type_definition() returns LF
	// CREATE TYPE accepts AS ENUM (...), AS RANGE (...), AS (...) and (INPUT = ...), anything else after AS is a base type of a domain
	$new_object = (preg_match('~^AS\s+(?!ENUM\b|RANGE\b|\()~i', $as) ? "DOMAIN" : "TYPE");
	$message = lang(263);
	// renaming and adding enum values are the only changes not requiring to re-create the type
	$alter = (!$_POST["drop"] && $TYPE != "" && $new_object == $object
		? ($as == $type["definition"] ? array() : add_enum_values($TYPE, $type["definition"], $as))
		: null
	);
	if ($alter !== null) {
		if ($TYPE != $name) {
			$alter[] = "ALTER $object " . idf_escape($TYPE) . " RENAME TO " . idf_escape($name); // after ADD VALUE which uses the original name
		}
		if (!$alter) {
			redirect($link);
		}
		$failed = false;
		foreach ($alter as $query) {
			if (!queries($query)) {
				$failed = true;
				break;
			}
		}
		queries_redirect($link, $message, !$failed);
	} else {
		// there's no CREATE OR REPLACE TYPE so the type is dropped and created again
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"DROP $object " . idf_escape($TYPE),
			"CREATE $new_object " . idf_escape($name) . " $as",
			"DROP $new_object " . idf_escape($name),
			"CREATE $new_object " . idf_escape($temp_name) . " $as",
			"DROP $new_object " . idf_escape($temp_name),
			$link,
			lang(264),
			$message,
			lang(265),
			$TYPE,
			$name
		);
	}
}

page_header(
	($TYPE != "" ? lang(266) . ": " . h($TYPE) : lang(267)),
	$error,
	"#user-types",
	"",
	($type_id === false),
	doc_link(array(
		'pgsql' => "sql-createtype.html",
		'cockroach' => "create-type",
	))
);

if (!$row) {
	$row["name"] = $TYPE;
	$row["as"] = ($TYPE != "" ? $type["definition"] : "AS ");
}
?>

<form method="post">
<p>
<?php
echo lang(219) . ": <input name='name' value='" . h($row['name']) . "' autocapitalize='off'>\n";
textarea("as", $row["as"]);
echo "<p><input type='submit' value='" . lang(24) . "'>\n";
if ($TYPE != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, $TYPE)) . ">\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["check"])) {
	?>
<?php
$TABLE = $_GET["check"];
$name = "$_GET[name]"; // drop_create() and idf_escape() don't accept null
$row = $_POST;

if ($row && !$error) {
	$location = ME . "table=" . url_escape($TABLE);
	$message_drop = lang(268);
	$message_alter = lang(269);
	$message_create = lang(270);
	// SQLite supports ADD and DROP CONSTRAINT since 3.53, DROP needs a name
	if (JUSH == "sqlite" && !(min_version(3.53) && ($name == "" || idx(driver()->checkConstraints($TABLE), $name) != $name))) {
		$add = ($row["drop"] ? "" : ($row["name"] != "" ? "CONSTRAINT " . idf_escape($row["name"]) . " " : "") . "CHECK ($row[clause])");
		queries_redirect(
			$location,
			($row["drop"] ? $message_drop : ($name != "" ? $message_alter : $message_create)),
			recreate_table($TABLE, $TABLE, array(), array(), array(), "", array(), "$name", $add)
		);
	} else {
		// there's no ALTER CHECK so the constraint is dropped and created again, the old one must survive an invalid new one
		$alter = "ALTER TABLE " . table($TABLE);
		$check = " CHECK ($row[clause])"; //! SQL injection
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"$alter DROP CONSTRAINT " . idf_escape($name),
			"$alter ADD" . ($row["name"] != "" ? " CONSTRAINT " . idf_escape($row["name"]) : "") . $check,
			"$alter DROP CONSTRAINT " . idf_escape($row["name"]),
			"$alter ADD CONSTRAINT " . idf_escape($temp_name) . $check,
			"$alter DROP CONSTRAINT " . idf_escape($temp_name),
			$location,
			$message_drop,
			$message_alter,
			$message_create,
			$name,
			$row["name"]
		);
	}
}

$not_found = false;
if (!$row) {
	$checks = driver()->checkConstraints($TABLE);
	$not_found = ($name != "" && !$checks[$name]);
	// SQLite identifies unnamed checks by their clause
	$row = array("name" => ($name == "" ? object_name("CHECK", $TABLE, array()) : ($checks[$name] != $name ? $name : "")), "clause" => $checks[$name]);
}

page_header(
	($name != "" ? lang(271) : lang(168)),
	$error,
	array("table" => $TABLE),
	h($name != "" ? $name : $TABLE),
	$not_found,
	doc_link(array(
		'sql' => "create-table-check-constraints.html",
		'mariadb' => "constraint/",
		'pgsql' => "ddl-constraints.html#DDL-CONSTRAINTS-CHECK-CONSTRAINTS",
		'cockroach' => "check",
		'mssql' => "relational-databases/tables/create-check-constraints",
		'sqlite' => "lang_createtable.html#check_constraints",
	))
);
?>

<form method="post">
<p><label><?php echo lang(219); ?>: <input name="name" value="<?php echo h($row["name"]); ?>" data-maxlength="64" autocapitalize="off"></label>
<p><?php textarea("clause", $row["clause"]); ?>
<p><input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($name != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $name)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["trigger"])) {
	?>
<?php
$TABLE = $_GET["trigger"];
$name = "$_GET[name]";
$trigger_options = trigger_options();
$row = trigger($name, $TABLE);
$not_found = ($name != "" && !$row);
$name_pattern = str_replace("{table}", $TABLE, adminer()->namePattern("TRIGGER"));
$row += array("Trigger" => strtr($name_pattern, array("{timing}" => "b", "{event}" => "i", "{columns}" => "", "{type}" => "row")));

if ($_POST) {
	if (!$error && in_array($_POST["Timing"], $trigger_options["Timing"]) && in_array($_POST["Event"], $trigger_options["Event"]) && in_array($_POST["Type"], $trigger_options["Type"])) {
		// don't use drop_create() because there may not be more triggers for the same action
		$on = " ON " . table($TABLE);
		$drop = "DROP TRIGGER " . idf_escape($name) . (JUSH == "pgsql" ? $on : "");
		$location = ME . "table=" . url_escape($TABLE);
		if ($_POST["drop"]) {
			query_redirect($drop, $location, lang(272));
		} else {
			if ($name != "") {
				queries($drop);
			}
			queries_redirect(
				$location,
				($name != "" ? lang(273) : lang(274)),
				queries(create_trigger($on, $_POST))
			);
			if ($name != "") {
				queries(create_trigger($on, $row + array("Type" => reset($trigger_options["Type"]))));
			}
		}
	}
	$row = $_POST;
}

page_header(
	($name != "" ? lang(275) : lang(171)),
	$error,
	array("table" => $TABLE),
	h($name != "" ? $name : $TABLE),
	$not_found,
	doc_link(array(
		'sql' => "create-trigger.html",
		'pgsql' => "sql-createtrigger.html",
		'cockroach' => "create-trigger",
		'mssql' => "t-sql/statements/create-trigger-transact-sql",
		'sqlite' => "lang_createtrigger.html",
		'oracle' => "lnpls/CREATE-TRIGGER-statement.html",
	))
);

$name_re = strtr(preg_quote($name_pattern), array('\{timing\}' => '[abi]', '\{event\}' => '[iud]*', '\{columns\}' => '.*', '\{type\}' => '(row|statement)'));
$trigger_change = on('change', 'triggerChange', "^$name_re$", $name_pattern);
$of_input = on('input', 'triggerChange', "^$name_re$", $name_pattern);
?>

<form method="post" id="form">
<table class="layout">
<tr><th><?php echo lang(276); ?>
<td><?php echo html_select("Timing", $trigger_options["Timing"], $row["Timing"], $trigger_change); ?>
<tr><th><?php echo lang(277); ?><td><?php echo html_select("Event", $trigger_options["Event"], $row["Event"], $trigger_change); ?>
<?php echo (in_array("UPDATE OF", $trigger_options["Event"]) ? " <input name='Of' value='" . h($row["Of"]) . "' class='hidden'$of_input>": ""); ?>
<tr><th><?php echo lang(65); ?><td><?php echo html_select("Type", $trigger_options["Type"], $row["Type"], $trigger_change); ?>
<tr><th><?php echo lang(219); ?><td><input name="Trigger" value="<?php echo h($row["Trigger"]); ?>" data-maxlength="64" autocapitalize="off">
</table>
<?php echo script("fire(qs('#form')['Timing'], 'change');"); ?>
<p><?php textarea("Statement", $row["Statement"]); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($name != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $name)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["user"])) {
	?>
<?php
/** Issue grant or revoke commands
* @param 'GRANT'|'REVOKE' $grant
* @param list<string> $privileges
* @return Result|bool
*/
function grant(string $grant, array $privileges, ?string $columns, string $on) {
	if (!$privileges) {
		return true;
	}
	if ($privileges == array("ALL PRIVILEGES", "GRANT OPTION")) {
		// can't be granted or revoked together
		return ($grant == "GRANT"
			? queries("$grant ALL PRIVILEGES$on WITH GRANT OPTION")
			: queries("$grant ALL PRIVILEGES$on") && queries("$grant GRANT OPTION$on")
		);
	}
	return queries("$grant " . preg_replace('~(GRANT OPTION)\([^)]*\)~', '\1', implode("$columns, ", $privileges) . $columns) . $on);
}

/** Execute a query with a password and remember it with the password replaced by a syntax error
* @param string $format sprintf() format with %s for $user and then for $pass
* @return Result|bool
*/
function queries_password(string $format, string $user, string $pass) {
	// the session must not store the password (even hashed, it is enough for MySQL authentication), the history must not replay the query with a different one
	remember_query(sprintf($format, $user, "<password>"));
	return connection()->query(sprintf($format, $user, q($pass)));
}

$USER = $_GET["user"];
$privileges = array("" => array("All privileges" => ""));
foreach (get_rows("SHOW PRIVILEGES") as $row) {
	foreach (explode(",", ($row["Privilege"] == "Grant option" ? "" : $row["Context"])) as $context) {
		$privileges[$context == "File access on server" ? "Server Admin" : $context][$row["Privilege"]] = $row["Comment"];
	}
}
unset($privileges["Server Admin"]["Usage"]);
foreach ($privileges["Tables"] as $key => $val) {
	unset($privileges["Databases"][$key]);
}

$new_grants = array();
if ($_POST) {
	foreach ($_POST["objects"] as $key => $val) {
		$new_grants[$val] = (array) $new_grants[$val] + idx($_POST["grants"], $key, array());
	}
}
$grants = array();

//! use information_schema for MySQL 5 - column names in column privileges are not escaped
$result = (isset($_GET["host"]) ? connection()->query("SHOW GRANTS FOR " . q($USER) . "@" . q($_GET["host"])) : null);
$not_found = (isset($_GET["host"]) && !$result); // the user doesn't exist
if ($result) {
	while ($row = $result->fetch_row()) {
		if (preg_match('~GRANT (.*) ON (.*) TO ~', $row[0], $match) && preg_match_all('~ *([^(,]*[^ ,(])( *\([^)]+\))?~', $match[1], $matches, PREG_SET_ORDER)) { //! escape the part between ON and TO
			foreach ($matches as $val) {
				if ($val[1] != "USAGE") {
					$grants["$match[2]$val[2]"][$val[1]] = true;
				}
				if (preg_match('~ WITH GRANT OPTION~', $row[0])) { //! don't check inside strings and identifiers
					$grants["$match[2]$val[2]"]["GRANT OPTION"] = true;
				}
			}
		}
	}
}

if ($_POST && !$error) {
	$old_user = (isset($_GET["host"]) ? q($USER) . "@" . q($_GET["host"]) : "''");
	if ($_POST["drop"]) {
		query_redirect("DROP USER $old_user", ME . "privileges=", lang(278));
	} else {
		$new_user = q($_POST["user"]) . "@" . q($_POST["host"]); // if $_GET["host"] is not set then $new_user is always different
		$pass = $_POST["pass"];

		$created = false;
		$result = true;
		if ($old_user != $new_user) {
			$created = queries_password("CREATE USER %s IDENTIFIED BY " . ($_POST["hashed"] ? "PASSWORD %s" : "%s"), $new_user, $pass);
			$result = $created;
		} elseif ($pass != "") {
			$result = queries_password("SET PASSWORD FOR %s = " . (min_version(8, 99) || $_POST["hashed"] ? "%s" : "PASSWORD(%s)"), $new_user, $pass);
		}

		if ($result) {
			$revoke = array();
			foreach ($new_grants as $object => $grant) {
				if (isset($_GET["grant"])) {
					$grant = array_filter($grant);
				}
				$grant = array_keys($grant);
				if (isset($_GET["grant"])) {
					// no rights to mysql.user table
					$revoke = array_diff(array_keys(array_filter($new_grants[$object], 'strlen')), $grant);
				} elseif ($old_user == $new_user) {
					$old_grant = array_keys((array) $grants[$object]);
					$revoke = array_diff($old_grant, $grant);
					$grant = array_diff($grant, $old_grant);
					unset($grants[$object]);
				}
				if (
					preg_match('~^(.+)\s*(\(.*\))?$~U', $object, $match) && (
					!grant("REVOKE", $revoke, $match[2], " ON $match[1] FROM $new_user") //! SQL injection
					|| !grant("GRANT", $grant, $match[2], " ON $match[1] TO $new_user"))
				) {
					$result = false;
					break;
				}
			}
		}

		if ($result && isset($_GET["host"])) {
			if ($old_user != $new_user) {
				queries("DROP USER $old_user");
			} elseif (!isset($_GET["grant"])) {
				foreach ($grants as $object => $revoke) {
					if (preg_match('~^(.+)(\(.*\))?$~U', $object, $match)) {
						grant("REVOKE", array_keys($revoke), $match[2], " ON $match[1] FROM $new_user");
					}
				}
			}
		}

		if ($result && !Queries::$queries) {
			redirect(ME . "privileges="); // nothing was changed
		}
		queries_redirect(ME . "privileges=", (isset($_GET["host"]) ? lang(279) : lang(280)), $result);

		if ($created) {
			// delete new user in case of an error
			connection()->query("DROP USER $new_user");
		}
	}
}

page_header(
	(isset($_GET["host"]) ? lang(50) . ": " . h("$USER@$_GET[host]") : lang(179)),
	$error,
	array("privileges" => array('', lang(86))),
	"",
	$not_found,
	doc_link(array('sql' => "grant.html", 'mariadb' => "grant")) // grant/ redirects to a search
);

$row = $_POST;
if ($row) {
	$grants = $new_grants;
} else {
	$row = $_GET + array("host" => get_val("SELECT SUBSTRING_INDEX(CURRENT_USER, '@', -1)")); // create user on the same domain by default
	$grants[(DB == "" || $grants ? "" : idf_escape(addcslashes(DB, "%_\\"))) . ".*"] = array();
}

?>
<form method="post">
<table class="layout">
<tr><th><?php echo lang(48); ?><td><input name="host" data-maxlength="60" value="<?php echo h($row["host"]); ?>" autocapitalize="off">
<tr><th><?php echo lang(50); ?><td><input name="user" data-maxlength="80" value="<?php echo h($row["user"]); ?>" autocapitalize="off">
<tr><th><?php echo lang(51); ?><td><input name="pass" id="pass" value="<?php echo h($row["pass"]); ?>" autocomplete="new-password">
<?php echo ($row["hashed"] ? "" : script("typePassword(qs('#pass'));")); ?>
<?php echo (min_version(8, 99) ? "" : checkbox("hashed", 1, $row["hashed"], lang(281), on('click', 'hashedClick'))); ?>
</table>

<?php
//! MAX_* limits, REQUIRE
echo "<table class='odds'>\n";
echo "<thead><tr><th colspan='2'>" . lang(86);
$i = 0;
foreach ($grants as $object => $grant) {
	echo '<th>' . ($object != "*.*"
		? "<input name='objects[$i]' value='" . h($object) . "' size='10' autocapitalize='off'>"
		: input_hidden("objects[$i]", "*.*") . "*.*"
	); //! separate db, table, columns, PROCEDURE|FUNCTION, routine
	$i++;
}
echo "<tbody>\n";

foreach (
	array(
		"" => "",
		"Server Admin" => lang(48),
		"Databases" => lang(17),
		"Tables" => lang(159),
		"Procedures" => lang(282),
	) as $context => $desc
) {
	foreach ((array) $privileges[$context] as $privilege => $comment) {
		echo "<tr><td" . ($desc ? ">$desc<td" : " colspan='2'") . ' lang="en" title="' . h($comment) . '">' . h($privilege);
		$i = 0;
		foreach ($grants as $object => $grant) {
			$name = "'grants[$i][" . h(strtoupper($privilege)) . "]'";
			$value = $grant[strtoupper($privilege)];
			if ($context == "Server Admin" && $object != (isset($grants["*.*"]) ? "*.*" : ".*")) {
				echo "<td>";
			} elseif (isset($_GET["grant"])) {
				echo "<td><select name=$name><option><option value='1'" . ($value ? " selected" : "") . ">" . lang(283)
					. "<option value='0'" . ($value == "0" ? " selected" : "") . ">" . lang(284) . "</select>";
			} else {
				echo "<td align='center'><label class='block'>";
				echo "<input type='checkbox' name=$name value='1'" . ($value ? " checked" : "") . ($privilege == "All privileges"
					? " id='grants-$i-all'" //! uncheck all except grant if all is checked
					: ($privilege == "Grant option" ? "" : on('click', 'grantsClick', "grants-$i-all"))
				) . ">";
				echo "</label>";
			}
			$i++;
		}
	}
}

echo "</table>\n";
?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if (isset($_GET["host"])) { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, "$USER@$_GET[host]")); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["processlist"])) {
	?>
<?php
if (support("kill")) {
	if ($_POST && !$error) {
		$killed = 0;
		foreach ((array) $_POST["kill"] as $val) {
			if (adminer()->killProcess($val)) {
				$killed++;
			}
		}
		queries_redirect(ME . "processlist=", lang(285, $killed), $killed || !$_POST["kill"]);
	}
}

page_header(lang(95), $error);
?>

<form method="post">
<div class="scrollable">
<table class="nowrap checkable odds"<?php echo on('click', 'tableClick') . on('dblclick', 'tableClick'); ?>>
<?php
// HTML valid because there is always at least one process
$i = -1;
foreach (adminer()->processList() as $i => $row) {
	if (!$i) {
		echo "<thead><tr lang='en'>" . (support("kill") ? "<td class='hover'>" : "");
		foreach ($row as $key => $val) {
			echo "<th>$key" . doc_link(array(
				'sql' => "show-processlist.html#processlist_" . strtolower($key),
				'pgsql' => "monitoring-stats.html#PG-STAT-ACTIVITY-VIEW",
				'oracle' => "refrn/V-SESSION.html",
			));
		}
		echo "<tbody>\n";
	}
	$id_key = (JUSH == "sql" ? "Id" : "pid");
	echo "<tr>" . (support("kill") ? "<td class='hover'>" . checkbox("kill[]", $row[$id_key], 0, "", "", "", "process-$i") : "");
	foreach ($row as $key => $val) {
		echo "<td" . ($key == $id_key ? " id='process-$i'" : "") . ">" . ($val != "" && (
			(JUSH == "sql" && $key == "Info" && preg_match("~Query|Killed~", $row["Command"])) ||
			(JUSH == "pgsql" && $key == "query") ||
			(JUSH == "oracle" && $key == "sql_text"))
			? "<code class='sql jush-" . JUSH . "' data-full='" . h($val) . "'>" . shorten_utf8($val, 100, "</code>")
				. ' <a href="' . h(($row["db"] != "" ? preg_replace('~&db=[^&]*~', '', ME) . "db=" . url_escape($row["db"]) . "&" : ME) . "sql=" . url_escape($val)) . '">' . lang(286) . '</a>'
				. ' ' . copy_icon()
			: h($val)
		);
	}
	echo "\n";
}
?>
</table>
</div>
<p>
<?php
echo script("copyCode(qsl('table'));");
if (support("kill")) {
	echo format_number($i + 1) . "/" . lang(287, max_connections());
	echo "<p><input type='submit' value='" . lang(288) . "'>\n";
}
echo input_token();
?>
</form>
<?php echo script("tableCheck();"); ?>
<?php
} elseif ($_GET["select"] != "") { // an empty select= is the database overview in a driver with a single table
	?>
<?php
$TABLE = $_GET["select"];
$table_status = table_status1($TABLE);
$indexes = indexes($TABLE);
$fields = fields($TABLE);
$foreign_keys = column_foreign_keys($TABLE);
$oid = $table_status["Oid"];

$rights = array(); // privilege => 0
$columns = array(); // selectable columns
$search_columns = array(); // searchable columns
$order_columns = array(); // sortable columns
$text_length = null; // null - no column can be shortened
foreach ($fields as $key => $field) {
	$name = adminer()->fieldName($field);
	$name_plain = html_entity_decode(strip_tags($name), ENT_QUOTES);
	if (isset($field["privileges"]["select"]) && $name != "") {
		$columns[$key] = $name_plain;
		if (is_shortable($field)) {
			$text_length = adminer()->selectLengthProcess();
		}
	}
	if (isset($field["privileges"]["where"]) && $name != "") {
		$search_columns[$key] = $name_plain;
	}
	if (isset($field["privileges"]["order"]) && $name != "") {
		$order_columns[$key] = $name_plain;
	}
	$rights += $field["privileges"];
}

list($select, $group) = adminer()->selectColumnsProcess($columns, $indexes);
$select = array_unique($select);
$group = array_unique($group);
$is_group = count($group) < count($select);
$where = adminer()->selectSearchProcess($fields, $indexes, $table_status);
$order = adminer()->selectOrderProcess($fields, $indexes);
if ($is_group) {
	// sorting by a column neither grouped nor aggregated is an error or sorts by a random row of the group
	$order = array_values(array_filter($order, function ($val) use ($select) {
		return in_array(preg_replace('~ DESC( NULLS LAST)?$~', '', $val), $select);
	}));
}
$limit = adminer()->selectLimitProcess();

if ($_GET["val"] && is_ajax()) {
	header("Content-Type: text/plain; charset=utf-8");
	foreach ($_GET["val"] as $unique_idf => $row) {
		$col = bracket_escape(key($row), true); // true - back
		$as = convert_field($fields[$col]);
		$select = array($as ?: idf_escape($col));
		$where[] = where_check(bracket_escape($unique_idf, true), $fields); // true - back
		$return = driver()->select($TABLE, $select, $where, $select);
		if ($return) {
			echo first($return->fetch_row());
		}
	}
	exit;
}

$primary = $unselected = array();
foreach ($indexes as $index) {
	if ($index["type"] == "PRIMARY") {
		$primary = array_flip($index["columns"]);
		$unselected = ($select ? $primary : array());
		foreach ($unselected as $key => $val) {
			if (in_array(idf_escape($key), $select)) {
				unset($unselected[$key]);
			}
		}
		break;
	}
}
if ($oid && !$primary) {
	$primary = $unselected = array($oid => 0);
	$indexes[] = array("type" => "PRIMARY", "columns" => array($oid));
}

if ($_POST && !$error) {
	$where_check = $where;
	if (!$_POST["all"] && is_array($_POST["check"])) {
		$checks = array();
		foreach ($_POST["check"] as $check) {
			$checks[] = where_check($check, $fields);
		}
		$where_check[] = "((" . implode(") OR (", $checks) . "))";
	}
	$where_export = $where_check; // the drivers unable to parse the query get the conditions in this array
	$where_check = ($where_check ? "\nWHERE " . implode(" AND ", $where_check) : "");
	if ($_POST["export"]) {
		save_settings(array("output" => $_POST["output"], "format" => $_POST["format"]), "adminer_import");
		dump_headers($TABLE);
		adminer()->dumpTable($TABLE, "");
		$select_export = ($select ?: array("*"));
		$convert_fields = convert_fields($columns, $fields, $select);
		if ($convert_fields) {
			$select_export[] = substr($convert_fields, 2); // 2 - strlen(", ")
		}
		$query = ""; // empty query - the driver selects the rows from the parts
		if (is_array($_POST["check"]) && !$primary) {
			$from = implode(", ", $select_export) . "\nFROM " . table($TABLE);
			$group_by = ($group && $is_group ? "\nGROUP BY " . implode(", ", $group) : "") . ($order ? "\nORDER BY " . implode(", ", $order) : "");
			$union = array();
			foreach ($_POST["check"] as $val) {
				// where is not unique so OR can't be used
				$union[] = "(SELECT" . limit($from, "\nWHERE " . ($where ? implode(" AND ", $where) . " AND " : "") . where_check($val, $fields) . $group_by, 1) . ")";
			}
			$query = implode(" UNION ALL ", $union);
		}
		adminer()->dumpData($TABLE, "table", $query, $select_export, $where_export, ($is_group ? $group : array()), $order);
		adminer()->dumpFooter();
		exit;
	}

	if (!adminer()->selectEmailProcess($where, $foreign_keys)) {
		if ($_POST["save"] || $_POST["delete"]) { // edit
			$result = true;
			$affected = 0;
			$begin = false;
			$set = array();
			if (!$_POST["delete"]) {
				foreach ($fields as $name => $val) {
					$idf = bracket_escape($name);
					if (isset($_POST["fields"][$idf]) || $_FILES["fields-$idf"]) {
						$val = process_input($fields[$name]);
						if ($val !== null && ($_POST["clone"] || $val !== false)) {
							$set[idf_escape($name)] = ($val !== false ? $val : idf_escape($name));
						}
					}
				}
			}
			if ($_POST["delete"] || $set) {
				$query = ($_POST["clone"] ? "INTO " . table($TABLE) . " (" . implode(", ", array_keys($set)) . ")\nSELECT " . implode(", ", $set) . "\nFROM " . table($TABLE) : "");
				if ($_POST["all"] || ($primary && is_array($_POST["check"])) || $is_group) {
					$result = ($_POST["delete"]
						? driver()->delete($TABLE, $where_check)
						: ($_POST["clone"]
							? queries("INSERT $query$where_check" . driver()->insertReturning($TABLE))
							: driver()->update($TABLE, $set, $where_check)
						)
					);
					$affected = connection()->affected_rows;
					if (is_object($result)) { // PostgreSQL with RETURNING fills num_rows
						$affected += $result->num_rows;
					}
				} else {
					$begin = count((array) $_POST["check"]) > 1 && driver()->begin();
					foreach ((array) $_POST["check"] as $val) {
						// where is not unique so OR can't be used
						$where2 = "\nWHERE " . ($where ? implode(" AND ", $where) . " AND " : "") . where_check($val, $fields);
						$result = ($_POST["delete"]
							? driver()->delete($TABLE, $where2, 1)
							: ($_POST["clone"]
								? queries("INSERT" . limit1($TABLE, $query, $where2))
								: driver()->update($TABLE, $set, $where2, 1)
							)
						);
						if (!$result) {
							break;
						}
						$affected += connection()->affected_rows;
					}
					if ($begin && $result && !driver()->commit()) { // $result is not overwritten to keep the Result object for last_id()
						$result = false;
					}
				}
			}
			$message = lang(181, $affected);
			if ($_POST["clone"] && $result && $affected == 1) {
				$last_id = last_id($result);
				if ($last_id) {
					$message = lang(202, " $last_id");
				}
			}
			queries_redirect(remove_from_uri($_POST["all"] && $_POST["delete"] ? "page|next" : ""), $message, $result);
			if ($begin) {
				driver()->rollback(); // after queries_redirect() to not overwrite error
			}
			if (!$_POST["delete"]) {
				$post_fields = (array) $_POST["fields"];
				edit_form($TABLE, array_intersect_key($fields, $post_fields), $post_fields, !$_POST["clone"], $error);
				page_footer();
				exit;
			}

		} elseif (!$_POST["import"]) { // modify
			$result = true;
			$affected = 0;
			$begin = count((array) $_POST["val"]) > 1 && driver()->begin();
			foreach ((array) $_POST["val"] as $unique_idf => $row) {
				$set = array();
				foreach ($row as $key => $val) {
					$key = bracket_escape($key, true); // true - back
					$set[idf_escape($key)] = (preg_match('~char|text|string~', $fields[$key]["type"]) || $val != "" ? adminer()->processInput($fields[$key], $val) : "NULL");
				}
				$result = driver()->update(
					$TABLE,
					$set,
					// true - back
					" WHERE " . ($where ? implode(" AND ", $where) . " AND " : "") . where_check(bracket_escape($unique_idf, true), $fields),
					($is_group || $primary ? 0 : 1),
					" "
				);
				if (!$result) {
					break;
				}
				$affected += connection()->affected_rows;
			}
			if ($begin) {
				$result = $result && driver()->commit();
			}
			queries_redirect(remove_from_uri(), lang(181, $affected), $result);
			if ($begin) {
				driver()->rollback(); // after queries_redirect() to not overwrite error
			}

		} else { // import
			save_settings(array("format" => $_POST["separator"]), "adminer_import");
			$file = get_file("csv_file", true);
			if (!is_string($file)) {
				$error = upload_error($file);
			} elseif (!preg_match('~~u', $file)) {
				$error = lang(289);
			} else {
				$cols = array_keys($fields);
				$separator = ($_POST["separator"] == "csv" ? "," : ($_POST["separator"] == "tsv" ? "\t" : ";"));
				$csv = parse_csv($file, $separator);
				$affected = count($csv);
				driver()->begin();
				$rows = array();
				foreach ($csv as $key => $values) {
					if (!$key && (driver()->primary != "" || !array_diff($values, $cols))) { //! doesn't work with column names containing ",\n
						// first row corresponds to column names - use it for table structure; the drivers without a schema don't know all columns and their order
						$cols = $values;
						$affected--;
					} else {
						$set = array();
						foreach ($values as $i => $col) {
							$field = idx($fields, $cols[$i], array("null" => true)); // unknown in the drivers without a schema
							$set[idf_escape($cols[$i])] = ($col == "" && $field["null"] ? "NULL" : q(csv_value($col)));
						}
						$rows[] = $set;
					}
				}
				$result = (!$rows || driver()->insertUpdate($TABLE, $rows, $primary));
				if ($result) {
					driver()->commit();
				}
				queries_redirect(remove_from_uri("page|next"), lang(290, $affected), $result);
				driver()->rollback(); // after queries_redirect() to not overwrite error
			}
		}
	}
}

$table_name = adminer()->tableName($table_status);
if (is_ajax()) {
	page_headers();
	ob_start();
} else {
	page_header(
		lang(69) . ": $table_name",
		$error,
		array(),
		"",
		(!$fields && support("table")),
		($fields ? doc_link(array(JUSH => driver()->tableHelp($TABLE, is_view($table_status)))) : "")
	);
}

$set = null;
if (isset($rights["insert"]) || !support("table")) {
	$set = "";
	foreach ((array) $_GET["where"] as $val) {
		$value = $val["val"];
		if (is_array($value)) { // enum checkboxes in Editor send the values prefixed by "val-"
			$value = (count($value) == 1 && preg_match('~^val-(.*)~s', reset($value), $match) ? $match[1] : "");
		}
		if (
			$val["col"] != "" && $value != ""
			&& ($val["op"] == "=" || (!$val["op"] && (is_array($val["val"]) || !preg_match('~[_%]~', $value)))) // an empty operator means LIKE in Editor
		) {
			$set .= "&set[" . url_escape(bracket_escape($val["col"])) . "]=" . url_escape($value);
		}
	}
}
adminer()->selectLinks($table_status, $set);

if (!$columns && support("table")) {
	echo "<p class='error'>" . lang(291) . "\n";
} else {
	echo "<form id='form'>\n";
	echo "<div hidden>";
	hidden_fields_get();
	echo (DB != "" ? input_hidden("db", DB) . (isset($_GET["ns"]) ? input_hidden("ns", $_GET["ns"]) : "") : ""); // not used in Editor
	echo input_hidden("select", $TABLE);
	echo "</div>\n";
	adminer()->selectColumnsPrint($select, $columns);
	adminer()->selectSearchPrint($where, $search_columns, $indexes, $table_status);
	adminer()->selectOrderPrint($order, $order_columns, $indexes);
	adminer()->selectLimitPrint($limit);
	if ($text_length !== null) {
		adminer()->selectLengthPrint($text_length);
	}
	adminer()->selectActionPrint($indexes);

	// the form carries a signature of the conditions, sending the form again confirms them also without Sec-Fetch-Site (old browsers, HTTP)
	$sql_conditions = array();
	foreach ((array) $_GET["where"] as $val) {
		if ($val["op"] == "SQL") {
			$sql_conditions[] = $val["val"];
		}
	}
	$sql_sig = ($sql_conditions && $_SERVER["HTTP_SEC_FETCH_SITE"] != "same-origin" ? hash_hmac('sha256', json_encode(array($TABLE, $sql_conditions)), $_SESSION["token"]) : "");
	echo ($sql_sig ? input_hidden("sql_sig", $sql_sig) : "");

	echo "</form>\n";

	if ($sql_sig && $_GET["sql_sig"] !== $sql_sig) {
		echo "<p class='error'>" . lang(128) . ' ' . lang(129) . "\n";
		page_footer();
		exit;
	}

	$page = $_GET["page"];
	$found_rows = null;
	if ($page == "last") {
		$found_rows = get_val(count_rows($TABLE, $where, $is_group, $group));
		$page = floor(max(0, intval($found_rows) - 1) / $limit);
	}

	$select2 = $select;
	$group2 = $group;
	if (!$select2) {
		$select2[] = "*";
		$convert_fields = convert_fields($columns, $fields, $select);
		if ($convert_fields) {
			$select2[] = substr($convert_fields, 2);
		}
	}
	foreach ($select as $key => $val) {
		$field = $fields[idf_unescape($val)];
		if ($field && ($as = convert_field($field))) {
			$select2[$key] = "$as AS $val";
		}
	}
	if (JUSH == "pgsql" || JUSH == "mssql") {
		// alias functions so that e.g. COUNT(DISTINCT a) and COUNT(*) don't collapse into a single 'count' column in fetch_assoc()
		foreach ((array) $_GET["columns"] as $key => $val) {
			if (isset($select2[$key]) && $val["fun"]) {
				$select2[$key] .= " AS " . idf_escape(apply_sql_function($val["fun"], ($val["col"] != "" ? $val["col"] : "*")));
			}
		}
	}
	if (!$is_group && $unselected) {
		foreach ($unselected as $key => $val) {
			$select2[] = idf_escape($key);
			if ($group2) {
				$group2[] = idf_escape($key);
			}
		}
	}
	$result = driver()->select($TABLE, $select2, $where, $group2, $order, $limit, $page, true);

	if (!is_object($result)) { // a query returning no result set can succeed, e.g. a multi-statement query in PostgreSQL
		echo "<p class='error'>" . (adminer()->error() ?: lang(33)) . "\n";
	} else {
		$email_fields = array();
		$rows = array();
		while ($row = $result->fetch_assoc()) {
			if ($page && JUSH == "oracle") {
				unset($row["RNUM"]);
			}
			$rows[] = $row;
		}

		// after Driver::select(), $_GET["next"] holds the cursor of the following page, "" if there is none
		$has_next = ($limit && (support("cursor") ? $_GET["next"] != "" : count($rows) >= $limit));
		if (is_ajax() && $has_next) {
			header("X-Next-Page: " . pagination_href($page + 1)); // the AJAX response contains only the rows so the link is not printed
		}

		if ($_GET["modify"] && $rows) { // without modify, the values are printed as links, only the checked checkboxes are sent
			$max_rows = max_input_vars(count($rows[0]) + 1, 20); // 1 - the checkbox of each row, 20 - the other inputs
			echo ($max_rows && count($rows) > $max_rows ? "<p class='error'>" . max_input_vars_error() . "\n" : "");
		}
		echo "<form method='post' enctype='multipart/form-data'" . on_upload_progress($upload_progress) . ">\n";

		// use count($rows) without LIMIT, COUNT(*) without grouping, FOUND_ROWS otherwise (slowest)
		if ($_GET["page"] != "last" && $limit && $group && $is_group && JUSH == "sql") {
			$found_rows = get_val(" SELECT FOUND_ROWS()"); // space to allow mysql.trace_mode
		}

		if (!$rows) {
			echo "<p class='message'>" . lang(22) . "\n";
		} else {
			$backward_keys = adminer()->backwardKeys($TABLE, $table_name);

			$result_columns = array(); // result column key => ["fun" => applied function, "col" => column the function is applied to]
			reset($select);
			foreach ($rows[0] as $key => $val) {
				if (!isset($unselected[$key])) {
					/** @var array{fun?:string, col?:string} */
					$val = idx($_GET["columns"], key($select)) ?: array();
					// $select is empty for SELECT * - the result column key is the column name
					$result_columns[$key] = array("fun" => $val["fun"], "col" => ($select ? $val["col"] : $key));
					next($select);
				}
			}

			echo "<div class='scrollable'>";
			echo "<table id='table' class='nowrap checkable odds'"
				. on('click', 'tableClick') . on('dblclick', 'tableClick') . on('keydown', 'editingKeydown') . ">\n";
			echo "<thead><tr>" . (!$group && $select
				? ""
				: "<td class='hover check sticky'><input type='checkbox' id='all-page' class='jsonly' title='" . lang(292) . "'" . on('click', 'formCheck', '^check') . ">");
			$names = array();
			$rank = 1;
			foreach ($result_columns as $key => $val) {
				$field = $fields[$val["col"]];
				$name = ($field ? adminer()->fieldName($field, $rank) : ($val["fun"] ? ($val["col"] != "" ? h($val["col"]) : "*") : h($key)));
				if ($name != "") {
					$rank++;
					$names[$key] = $name;
					$column = idf_escape($key);
					$href = remove_from_uri('(order|desc)[^=]*|page|next') . '&order[0]=' . url_escape($key); // next - the cursor is bound to the previous order
					$desc = "&desc[0]=1";
					$sort_column = preg_replace('~ DESC( NULLS LAST)?$~', '', $order[0]);
					$sorted = ($sort_column == $column || $sort_column == $key); // $sort_column == $key - COUNT(*)
					echo "<th id='th[" . h(bracket_escape($key)) . "]'" . ($sorted ? " aria-sort='" . ($sort_column == $order[0] ? "ascending" : "descending") . "'" : "") . ">";
					$fun = apply_sql_function(h($val["fun"]), $name);
					$sortable = isset($field["privileges"]["order"]) || $val["fun"];
					echo ($sortable ? "<a href='" . h($href . ($sorted && $sort_column == $order[0] ? $desc : '')) . "'>$fun</a>" : $fun);
					echo doc_link(array(JUSH => idx($field, "doc")));
					$menu = ($sortable ? "<a href='" . h($href . $desc) . "' title='" . lang(74) . "' class='text'> ↓</a>" : '');
					if (!$val["fun"] && isset($field["privileges"]["where"])) {
						$menu .= "<a href='#fieldset-search' title='" . lang(18) . "' class='text jsonly'" . on('click', 'selectSearch', $key) . "> =</a>";
					}
					echo ($menu ? "<span class='column'>$menu</span>" : "");
				}
			}

			$lengths = array();
			if ($_GET["modify"]) {
				foreach ($rows as $row) {
					foreach ($row as $key => $val) {
						$lengths[$key] = max($lengths[$key], min(40, utf8_length((string) $val)));
					}
				}
			}

			$highlights = array(); // column => regular expressions matching the searched values
			$highlight_nulls = array(); // column => true
			foreach ((array) $_GET["where"] as $val) {
				$val += array("col" => "", "op" => "", "val" => "");
				$col = $val["col"];
				$search = $val["val"];
				if (
					!is_array($search) // $search is an array in Editor for enum
					&& ($search != "" || preg_match('~NULL$~', $val["op"]))
					&& (!$val["op"] || in_array($val["op"], adminer()->operators($table_status)))
				) {
					$like = strtr(preg_quote($search), array("%" => ".*?", "_" => "."));
					$patterns = array("LIKE %%" => $like, "ILIKE %%" => $like, "REGEXP" => $search)
						+ (JUSH == "pgsql" ? array("~" => $search, "~*" => $search) : array()) // ~ in IGDB is not a regular expression
						+ ($col != "" ? array() : array( // the other operators would highlight the whole column
							"=" => '^' . preg_quote($search) . '\z',
							"IN" => '^(?:' . implode("|", array_map('preg_quote', array_map('trim', explode(",", $search)))) . ')\z',
							"LIKE" => "^$like\\z",
							"ILIKE" => "^$like\\z",
							"FIND_IN_SET" => '(?<=^|,)' . preg_quote($search) . '(?=,|\z)',
						));
					foreach (($col != "" ? array($col => $fields[$col]) : $fields) as $name => $field) {
						if ($col != "" || is_searchable($field, $val)) {
							$op = $val["op"] ?: (!preg_match('~' . text_type() . '~', $field["type"]) ? "IN" : (preg_match('~%~', $search) ? "LIKE" : "LIKE %%")); // Editor
							if (isset($patterns[$op])) {
								$ci = preg_match('~^ILIKE|\*$~', $op) || ($op != "~" && preg_match('~^(sql|mssql|sqlite)$~', JUSH)); // ~* is case-insensitive in PostgreSQL
								$highlights[$name][] = "(?" . ($ci ? "i" : "") . ":$patterns[$op])";
							} elseif ($op == "IS NULL" && $col == "") {
								$highlight_nulls[$name] = true;
							}
						}
					}
				}
			}

			echo ($backward_keys ? "<th>" . lang(293) : "") . "<tbody>\n";
			$text_href = h(remove_from_uri("text_length") . "&text_length=");
			if (is_ajax()) {
				ob_end_clean();
			}

			foreach (adminer()->rowDescriptions($rows, $foreign_keys) as $n => $row) {
				$unique_array = unique_array($rows[$n], $indexes);
				$has_key = ($unique_array || $is_group); // the grouped columns identify the row
				if (!$unique_array) {
					$unique_array = array();
					foreach ($rows[$n] as $key => $val) {
						// the columns added to identify the row are not in $result_columns, they never have a function
						if (!in_array(idx(idx($result_columns, $key, array()), "fun"), driver()->grouping)) {
							$unique_array[$key] = $val;
						}
					}
				}
				$unique_idf = "";
				$i = 0;
				foreach ($unique_array as $key => $val) {
					$result_column = idx($result_columns, $key, array()); // the columns added to identify the row are not selected
					if ($select && $result_column && !isset($fields[$result_column["col"]])) {
						continue; // an expression typed by a plugin can't identify the row
					}
					$fun = idx($result_column, "fun", "");
					$col = ($fun ? $result_column["col"] : $key);
					$field = (array) $fields[$col];
					$is_binary = is_blob($field); // binary and varbinary are converted to hexadecimal so they are not shortened
					if (!$fun && strlen($val) > 64 && driver()->md5(idf_escape($col), $field)) {
						$fun = "md5"; // the value is too long for the URL
						$val = md5($is_binary ? (string) driver()->value($val, $field) : $val); // value() decodes bytea in PostgreSQL
					}
					if ($fun) {
						// indexed, the same column can be selected with two functions; the value is omitted if it is NULL
						$unique_idf .= "&fun[$i]=" . url_escape($fun) . "&col[$i]=" . url_escape($col) . ($val !== null ? "&val[$i]=" . url_escape($val === false ? "f" : $val) : "");
						$i++;
					} else {
						$unique_idf .= "&" . ($val !== null
							? "where[" . url_escape(bracket_escape($col)) . "]=" . url_escape($val === false ? "f" : $val)
							: "null[]=" . url_escape($col)
						);
					}
				}

				// the row is named by its displayed key cells or by its first cell
				$idf = bracket_escape($unique_idf);
				$label_id = function ($key) use ($idf) {
					$id = "val[$idf][" . bracket_escape($key) . "]";
					return (preg_match('~\s~', $id) ? "" : h($id)); // whitespace would separate the ids in aria-labelledby
				};
				$label_ids = array_filter(array_map($label_id, ($has_key ? array_keys(array_intersect_key($unique_array, $names)) : array())));
				if (!$label_ids && $names) {
					$label_ids = array_filter(array($label_id(key($names))));
				}
				$label_ids = implode(" ", $label_ids);

				echo "<tr>" . (!$group && $select ? "" : "<td class='hover check sticky'>"
					. ($is_group || information_schema(DB) ? "" : "<a href='" . h(ME . "edit=" . url_escape($TABLE) . $unique_idf) . "' class='edit'"
						. ($label_ids ? " id='edit-$n' aria-labelledby='edit-$n $label_ids'" : "") . ">" . lang(294) . "</a> ")
					. checkbox("check[]", substr($unique_idf, 1), in_array(substr($unique_idf, 1), (array) $_POST["check"]), "", "", "", $label_ids)
				);

				foreach ($row as $key => $val) {
					if (isset($names[$key])) {
						$fun = $result_columns[$key]["fun"];
						$col = $result_columns[$key]["col"];
						$field = (array) $fields[$key];
						if ($val != "" && (!isset($email_fields[$key]) || $email_fields[$key] != "")) {
							$email_fields[$key] = (is_mail($val) ? $names[$key] : ""); //! filled e-mails can be contained on other pages
						}

						$link = "";
						if (is_blob($field) && $val != "") {
							$link = ME . 'download=' . url_escape($TABLE) . '&field=' . url_escape($key) . $unique_idf;
						}
						if (!$link && $val !== null) { // link related items
							foreach ((array) $foreign_keys[$key] as $foreign_key) {
								if (count($foreign_keys[$key]) == 1 || end($foreign_key["source"]) == $key) {
									$link = "";
									foreach ($foreign_key["source"] as $i => $source) {
										$link .= where_link($i, $foreign_key["target"][$i], $rows[$n][$source]);
									}
									// InnoDB supports non-UNIQUE keys
									$link = ($foreign_key["db"] != "" ? preg_replace('~&db=[^&]*~', "&db=" . url_escape($foreign_key["db"]), ME) : ME)
										. 'select=' . url_escape($foreign_key["table"]) . $link;
									if ($foreign_key["ns"] != "") {
										$link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($foreign_key["ns"]), $link);
									}
									if (count($foreign_key["source"]) == 1) {
										break;
									}
								}
							}
						}
						if ($fun == "count" && $col == "") { // COUNT(*)
							$link = ME . "select=" . url_escape($TABLE);
							$i = 0;
							foreach ((array) $_GET["where"] as $v) {
								if (!array_key_exists($v["col"], $unique_array)) {
									$link .= where_link($i++, $v["col"], $v["val"], $v["op"]);
								}
							}
							foreach ($unique_array as $k => $v) {
								if (idx(idx($result_columns, $k, array()), "fun")) {
									$link = ""; // a search condition can't apply a function so the rows of the group can't be found
									break;
								}
								$link .= where_link($i++, $k, $v);
							}
						}

						$html = select_value($val, $link, $field, $text_length, ($fun ? array() : idx($highlights, $key, array())));
						if ($val === null && !$fun && isset($highlight_nulls[$key])) {
							$html = "<mark>$html</mark>";
						}
						// PHP decodes the parameter name once and then parses the brackets, the identifier must not contain any
						$idf = bracket_escape($unique_idf);
						$id = h("val[$idf][" . bracket_escape($key) . "]");
						$posted = idx(idx($_POST["val"], $idf), bracket_escape($key));
						$update = idx($field["privileges"], "update") && !is_identity_always($field);
						$edit_val = $rows[$n][$key]; // $val can be replaced by rowDescriptions()
						$editable = !is_array($row[$key]) && !is_blob($field) && is_utf8($edit_val) && !$fun && !$field["generated"] && $update;
						$type = ($fun == "min" || $fun == "max" ? $fields[$col]["type"] : $field["type"]);
						$text = preg_match('~text|json|lob~', $type);
						$is_number = preg_match(number_type(), $type) || preg_match('~^(avg|ceil|char_length|count|count distinct|floor|len|length|round|sum|time_to_sec)$~', $fun);
						echo "<td id='$id'" . ($is_number && ($val === null || is_numeric(strip_tags($html)) || $type == "money") ? " class='number'" : "");
						if (($_GET["modify"] && $editable && $edit_val !== null) || $posted !== null) {
							$h_value = h($posted !== null ? $posted : $edit_val);
							echo ">" . ($text
								? "<textarea name='$id' cols='30' rows='" . (substr_count($edit_val, "\n") + 1) . "'>\n$h_value</textarea>" // \n to preserve the leading newline
								: "<input name='$id' value='$h_value' size='$lengths[$key]'>"
							);
						} else {
							$long = (strpos($html, "<i>…</i>") !== false); // at 0 with text_length=0
							if ($long && !$fun && $field && $val === $edit_val) {
								// out of the wrapping elements - a link can't be nested in the link to a related item, syntax highlighting rewrites <code>
								$html = preg_replace('~<i>…</i>((</\w+>)*)$~', "\\1<a href='" . addcslashes($text_href, '\\$') . "'" . on('click', 'selectLoadText') . ">…</a>", $html);
							}
							$edit_text = adminer()->editVal($edit_val, $field); // processInput() converts it back
							echo ($update
								? " data-text='" . ($long ? 2 : ($text ? 1 : 0)) . "'"
									. ($editable ? "" : " data-warning='" . lang(295) . "'")
									// the displayed text differs from the value if it is NULL, a description or if a plugin changes it in selectVal(), long text is loaded by AJAX
									. ($editable && !$long && html_entity_decode(strip_tags($html), ENT_QUOTES, "UTF-8") !== $edit_text
										? " data-value='" . h($edit_text) . "'"
										: ""
									)
								: ""
							) . ">$html";
						}
					}
				}

				if ($backward_keys) {
					echo "<td>";
				}
				adminer()->backwardKeysPrint($backward_keys, $rows[$n]);
				echo "</tr>\n"; // close to allow white-space: pre
			}

			if (is_ajax()) {
				exit;
			}
			echo "</table>\n";
			echo "</div>\n";
		}

		if (!is_ajax()) {
			$adminer_import = get_settings("adminer_import");

			if ($rows || $page || $has_next) { // $has_next - a cursor driver can return no rows on the first page
				$exact_count = true;
				if ($_GET["page"] != "last") {
					if (!$limit || (count($rows) < $limit && ($rows || !$page))) {
						$found_rows = ($page ? $page * $limit : 0) + count($rows);
					} elseif (JUSH != "sql" || !$is_group) {
						$found_rows = ($is_group ? null : found_rows($table_status, $where));
						$exact_count = !driver()->hasEstimatedRows();
						if ($found_rows === null || (!$exact_count && $found_rows < max(1e4, 2 * ($page + 1) * $limit))) {
							// slow with big tables
							$found_rows = first(slow_query(count_rows($TABLE, $where, $is_group, $group)));
							$exact_count = true;
						}
					}
				}

				if (!support("cursor")) { // the number of the following rows is known
					$has_next = (($found_rows === false ? count($rows) + 1 : $found_rows - $page * $limit) > $limit);
				}

				$pagination = ($limit && ($has_next || $page));
				if ($pagination) {
					echo ($has_next
						? '<p><a href="' . h(pagination_href($page + 1)) . '" class="loadmore"'
							. on('click', 'selectLoadMore', lang(296)) . '>'
							. lang(297) . '</a>'
						: ''
					);
					echo "\n";
				}

				echo "<div class='footer'><div>\n";
				if ($pagination) {
					// display first, previous 4, next 4 and last page
					$max_page = ($found_rows === false
						? $page + ($rows ? (count($rows) >= $limit ? 2 : 1) : 0)
						: floor(($found_rows - 1) / $limit)
					);
					echo "<fieldset><legend>" . lang(298) . "</legend>";
					if (!support("cursor")) {
						echo pagination(0, $page) . ($page > 5 ? " …" : "");
						for ($i = max(1, $page - 4); $i < min($max_page, $page + 5); $i++) {
							echo pagination($i, $page);
						}
						if ($max_page > 0) {
							echo ($page + 5 < $max_page ? " …" : "");
							echo ($exact_count && $found_rows !== false
								? pagination($max_page, $page)
								: " <a href='" . h(remove_from_uri("page") . "&page=last") . "' title='~$max_page'>" . lang(299) . "</a>"
							);
						}
					} else { // only the existence of the following page is known
						echo pagination(0, $page) . ($page > 1 ? " …" : "");
						echo ($page ? pagination($page, $page) : "");
						echo ($has_next ? pagination($page + 1, $page) . " …" : "");
					}
					echo "</fieldset>\n";
				}

				echo "<fieldset>";
				echo "<legend>" . lang(300) . "</legend>";
				$display_rows = ($exact_count ? "" : "~ ") . $found_rows;
				$label = ($found_rows !== false ? ($exact_count ? "" : "~ ") . lang(184, $found_rows) : "");
				echo checkbox("all", 1, 0, $label, on('click', 'countRows', $display_rows)) . "\n";
				echo "</fieldset>\n";

				if (adminer()->selectCommandPrint()) {
					?>
<fieldset<?php echo ($_GET["modify"] ? '' : " title='" . lang(185) . "'"); ?>>
<legend><a href='<?php echo h($_GET["modify"] ? remove_from_uri("modify") : relative_uri() . "&modify=1"); ?>'><?php echo lang(301); ?></a></legend><div>
<input type='submit' id='save' value='<?php echo lang(24); ?>'<?php echo ($_GET["modify"] || $_POST["val"] ? '' : " class='jsonly' disabled"); ?>>
</div></fieldset>

<fieldset><legend><?php echo lang(154); ?> <span id="selected"></span></legend><div>
<input type='submit' name='edit' value='<?php echo lang(20); ?>'>
<?php echo (support("sql") ? "<input type='submit' name='clone' value='" . lang(286) . "'>\n" : ""); // uses INSERT SELECT ?>
<input type='submit' name='delete' value='<?php echo lang(28); ?>'<?php echo confirm(); ?>>
</div></fieldset>
<?php
				}

				$format = adminer()->dumpFormat();
				foreach ((array) $_GET["columns"] as $column) {
					if ($column["fun"] || ($column["col"] != "" && !isset($fields[$column["col"]]))) { // an expression typed by a plugin has no column to insert into
						unset($format['sql']);
						break;
					}
				}
				if ($format) {
					print_fieldset("export", lang(91) . " <span id='selected2'></span>");
					$output = adminer()->dumpOutput();
					echo ($output ? html_select("output", $output, $adminer_import["output"]) . " " : "");
					echo html_select("format", $format, $adminer_import["format"]);
					echo " <input type='submit' name='export' value='" . lang(91) . "'>\n";
					echo "</div></fieldset>\n";
				}

				adminer()->selectEmailPrint(array_filter($email_fields, 'strlen'), $columns);
				echo "</div></div>\n";
			}

			if (adminer()->selectImportPrint()) {
				echo "<p>";
				echo "<a href='#import' class='toggle'>" . lang(90) . "</a>";
				echo "<span id='import'" . ($_POST["import"] ? "" : " class='hidden'") . ">: ";
				echo ($upload_progress ? input_hidden(ini_get("session.upload_progress.name"), $upload_progress) : "");
				echo file_input(" name='csv_file'", " "
					. html_select("separator", array("csv" => "CSV,", "csv;" => "CSV;", "tsv" => "TSV"), $adminer_import["format"])
					. " <input type='submit' name='import' value='" . lang(90) . "'>"
					. ($upload_progress ? " <progress class='jsonly hidden' max='1' value='0'></progress>" : ""))
				;
				echo "</span>";
			}

			echo input_token();
			echo "</form>\n";
			echo (!$group && $select ? "" : script("tableCheck();"));
		}
	}
}

if (is_ajax()) {
	ob_end_clean();
	exit;
}

} elseif (isset($_GET["variables"])) {
	?>
<?php
$status = isset($_GET["status"]);
page_header($status ? lang(97) : lang(96));

$variables = ($status ? adminer()->showStatus() : adminer()->showVariables());
if (!$variables) {
	echo "<p class='message'>" . lang(22) . "\n";
} else {
	echo "<table>\n";
	foreach ($variables as $row) {
		echo "<tr>";
		$key = array_shift($row);
		echo "<th><code class='jush-" . JUSH . ($status ? "status" : "set") . "'>" . h($key) . "</code>";
		foreach ($row as $val) {
			echo "<td>" . nl_br(h($val));
		}
	}
	echo "</table>\n";
}

} elseif (isset($_GET["script"])) {
	?>
<?php
header("Content-Type: application/json; charset=utf-8");

if ($_GET["script"] == "db") {
	$sums = array("Data_length" => 0, "Index_length" => 0, "Data_free" => 0);
	foreach (table_status() as $name => $table_status) {
		json_row("Comment-$name", h($table_status["Comment"]) . ($table_status["Error"] ? " <span class='error'>" . h($table_status["Error"]) . "</span>" : ""));
		if (!is_view($table_status) || preg_match('~materialized~i', $table_status["Engine"])) {
			foreach (array("Engine", "Collation") as $key) {
				json_row("$key-$name", h($table_status[$key]));
			}
			foreach (array_keys($sums + array("Auto_increment" => 0, "Rows" => 0)) as $key) {
				if (array_key_exists($key, $table_status)) {
					json_row("$key-$name", format_status($table_status, $key));
				}
				if ($table_status[$key] != "" && isset($sums[$key])) {
					// ignore innodb_file_per_table because it is not active for tables created before it was enabled
					$sums[$key] += ($table_status["Engine"] != "InnoDB" || $key != "Data_free" ? $table_status[$key] : 0);
				}
			}
		}
	}
	if (function_exists('Adminer\db_status')) {
		$sums = db_status();
	}
	foreach ($sums as $key => $val) {
		json_row("sum-$key", adminer()->formatSizeValue($val));
	}
	json_row("");

} else { // connect
	foreach (count_tables(adminer()->databases(false)) as $db => $val) {
		json_row("tables-$db", format_number($val));
		json_row("size-$db", db_size($db));
	}
	json_row("");
}

exit; // don't print footer

} else {
	?>
<?php
if (!isset($_GET["select"]) && support("single_table")) { // there is nothing to choose from, take the user to the only table
	$tables = tables_list();
	if ($tables) {
		redirect(ME . (support("table") ? "table=" : "select=") . url_escape(key($tables)));
	}
}
$me = ME . (isset($_GET["select"]) ? "select=&" : ""); // an empty select= is this page in a driver with a single table, ME doesn't carry it

$tables_views = array_merge((array) $_POST["tables"], (array) $_POST["views"]);

if ($tables_views && !$error && !$_POST["search"]) {
	$result = true;
	$message = "";
	if (JUSH == "sql" && $_POST["tables"] && count($_POST["tables"]) > 1 && ($_POST["drop"] || $_POST["truncate"] || $_POST["copy"])) {
		queries("SET foreign_key_checks = 0"); // allows to truncate or drop several tables at once
	}

	if ($_POST["truncate"]) {
		if ($_POST["tables"]) {
			$result = truncate_tables($_POST["tables"]);
		}
		$message = lang(302);
	} elseif ($_POST["move"]) {
		$result = move_tables((array) $_POST["tables"], (array) $_POST["views"], $_POST["target"]);
		$message = lang(303);
	} elseif ($_POST["copy"]) {
		$result = copy_tables((array) $_POST["tables"], (array) $_POST["views"], $_POST["target"]);
		$message = lang(304);
	} elseif ($_POST["drop"]) {
		if ($_POST["views"]) {
			$result = drop_views($_POST["views"]);
		}
		if ($result && $_POST["tables"]) {
			$result = drop_tables($_POST["tables"]);
		}
		$message = lang(305);
	} elseif (JUSH == "sqlite" && $_POST["check"]) {
		foreach ((array) $_POST["tables"] as $table) {
			foreach (get_rows("PRAGMA integrity_check(" . q($table) . ")") as $row) {
				$message .= "<b>" . h($table) . "</b>: " . h($row["integrity_check"]) . "<br>";
			}
		}
	} elseif (JUSH == "mssql" && $_POST["check"]) {
		foreach ((array) $_POST["tables"] as $table) {
			foreach (get_rows("DBCC CHECKTABLE (" . q(table($table)) . ") WITH TABLERESULTS") as $row) {
				$message .= "<b>" . h($table) . "</b>: " . h($row["MessageText"]) . "<br>";
			}
		}
	} elseif (JUSH != "sql") {
		$result = (JUSH == "sqlite"
			? queries("VACUUM")
			: apply_queries("VACUUM" . ($_POST["optimize"] ? " ANALYZE" : ""), (array) $_POST["tables"])
		);
		$message = lang(306);
	} elseif (!$_POST["tables"]) {
		$message = lang(19);
	} elseif (
		$result = queries(($_POST["optimize"] ? "OPTIMIZE" : ($_POST["check"] ? "CHECK" : ($_POST["repair"] ? "REPAIR" : "ANALYZE")))
			. " TABLE " . implode(", ", array_map('Adminer\idf_escape', $_POST["tables"])))
	) {
		while ($row = $result->fetch_assoc()) {
			$message .= "<b>" . h($row["Table"]) . "</b>: " . h($row["Msg_text"]) . "<br>";
		}
	}

	queries_redirect(relative_uri(), $message, $result);
}

page_header(($_GET["ns"] == "" ? lang(17) . ": " . h(DB) : lang(16) . ": " . h($_GET["ns"])), $error, true);

if (adminer()->homepage()) {
	if ($_GET["ns"] !== "") {
		if (support("scheme") && support("comment")) {
			$comment = schema_comment($_GET["ns"]);
			if ($comment != "") {
				echo "<p class='nowrap'>" . lang(66) . ": " . adminer()->commentValue('SCHEMA', $comment) . "\n";
			}
		}
		$order = $_GET["order"];
		$full = ($order || support("fast_status")); // whether to print the full table_status() without a background request
		echo "<div>\n";
		echo "<h3 id='tables-views'>" . lang(307) . "</h3>\n";
		$tables_list = ($full ? table_status() : tables_list());
		$filter = $_GET["filter"]; // sent by the Ctrl+K box without JavaScript
		if ($filter != "") {
			foreach ($tables_list as $table => $status) {
				if (stripos("$table", $filter) === false) {
					unset($tables_list[$table]);
				}
			}
		}
		if (!$tables_list) {
			echo "<p class='message'>" . lang(19) . "\n";
		} else {
			echo "<form method='post'>\n";
			if (support("table")) {
				echo "<fieldset><legend>" . lang(15) . " <span id='selected2'></span></legend><div>";
				$op = idx($_POST, "op", JUSH == "elastic" ? "should" : "LIKE %%");
				echo html_select("op", adminer()->operators(), $op);
				$query = ($_POST ? $_POST["query"] : $_GET["query"]); // GET is used by the Ctrl+K box
				echo " <input type='search' name='query' value='" . h($query != "" ? $query : $filter) . "'" . on('keydown', 'submitKeydown', 'search') . ">";
				echo " <input type='submit' name='search' value='" . lang(18) . "'>\n";
				echo "</div></fieldset>\n";
				if (!$error && (!$_POST || $_POST["search"]) && $query != "") {
					search_tables($query, $op);
				}
			}
			echo "<div class='scrollable'>\n";
			echo "<table class='nowrap checkable odds'" . on('click', 'tableClick') . on('dblclick', 'tableClick') . ">\n";
			echo '<thead><tr>';
			echo '<td class="hover"><input id="check-all" type="checkbox" class="jsonly" title="' . lang(178) . '"' . on('click', 'formCheck', '^(tables|views)\[') . '>';
			$columns = array(
				"Name" => (support("table") || support("indexes") ? array(lang(159), "table", lang(58)) : array(lang(159))),
				"Engine" => array(lang(308) . doc_link(array('sql' => 'storage-engines.html'))),
			);
			$collations = collations();
			if ($collations) {
				$columns["Collation"] = array(lang(150) . doc_link(array('sql' => 'charset-charsets.html', 'mariadb' => 'supported-character-sets-and-collations/')));
			}
			if (function_exists('Adminer\alter_table')) {
				$columns["Data_length"] = array(
					lang(309) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'functions-admin.html#FUNCTIONS-ADMIN-DBOBJECT', 'oracle' => 'refrn/ALL_TABLES.html')),
					"create",
					lang(60),
				);
			}
			if (support("indexes")) {
				$columns["Index_length"] = array(
					lang(310) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'functions-admin.html#FUNCTIONS-ADMIN-DBOBJECT')),
					"indexes",
					lang(162),
				);
			}
			$columns["Data_free"] = array(lang(311) . doc_link(array('sql' => 'show-table-status.html')), "edit", lang(61));
			if (function_exists('Adminer\alter_table')) {
				$columns["Auto_increment"] = array(
					lang(67) . doc_link(array('sql' => 'example-auto-increment.html', 'mariadb' => 'auto_increment/')),
					"auto_increment=1&create",
					lang(60),
				);
			}
			$columns["Rows"] = array(
				lang(312) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'catalog-pg-class.html#CATALOG-PG-CLASS', 'oracle' => 'refrn/ALL_TABLES.html')),
				"select",
				lang(57),
			);
			if (support("comment")) {
				$columns["Comment"] = array(
					lang(66) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'functions-info.html#FUNCTIONS-INFO-COMMENT-TABLE', 'cockroach' => 'comment-on')),
				);
			}
			$columns = adminer()->tablesColumns($columns);
			$name_column = $columns["Name"];
			unset($columns["Name"]); // printed separately, it is always the first column
			// without $order, the tables are sorted by name, except in SQLite and MongoDB which put the sqlite_ and system. tables last
			echo '<th class="sticky"' . (!$order && !preg_match('~^(sqlite|mongo)$~', JUSH) ? " aria-sort='ascending'" : '') . '><a href="' . h(substr($me, 0, -1)) . "\">$name_column[0]</a>";
			$asc_columns = array('Engine', 'Collation', 'Comment'); // the other columns are sorted descending
			foreach ($columns as $key => $column) {
				echo "<th" . ($order == $key ? " aria-sort='" . (in_array($key, $asc_columns) ? "ascending" : "descending") . "'" : "")
					. "><a href='" . h($me) . "order=$key'>$column[0]</a>"
				;
			}
			echo "<tbody>\n";

			if ($order) {
				uasort($tables_list, function ($a, $b) use ($order, $asc_columns) {
					$return = ($a[$order] < $b[$order] ? -1 : ($a[$order] > $b[$order] ? 1 : 0)); // <=> available since PHP 7.1
					return (in_array($order, $asc_columns) ? $return : -$return);
				});
			}

			$tables = 0;
			$sums = array("Data_length" => 0, "Index_length" => 0, "Data_free" => 0);
			$i = 0;
			foreach ($tables_list as $name => $status) {
				$view = ($full ? is_view($status) : $status !== null && !preg_match('~table|sequence~i', $status));
				$status = ($full ? $status : array('Engine' => $status));
				$id = "table-" . ($i++);
				echo '<tr><td class="hover">' . checkbox(($view ? "views[]" : "tables[]"), $name, in_array("$name", $tables_views, true), "", "", "", $id); // "$name" to check numeric table names
				echo '<th class="sticky">' . ($name_column[1]
					? "<a href='" . h(ME . "$name_column[1]=") . url_escape($name) . "' title='$name_column[2]' id='$id'>" . h($name) . '</a>'
					: h($name)
				);
				if ($view && !preg_match('~materialized~i', $status['Engine'])) {
					$title = lang(158);
					echo '<td colspan="' . (count($columns) - ($columns["Rows"] ? 1 : 0) - ($columns["Comment"] ? 1 : 0)) . '">'
						. (support("view") ? "<a href='" . h(ME) . "view=" . url_escape($name) . "' title='" . lang(59) . "'>$title</a>" : $title);
					if ($columns["Rows"]) {
						echo "<td align='right'><a href='" . h(ME) . "select=" . url_escape($name) . "' title='" . lang(57) . "'>?</a>";
					}
					if ($columns["Comment"]) {
						echo '<td>' . h($status['Comment']);
					}
				} else {
					if ($full) {
						foreach (array_keys($sums) as $key) {
							// ignore innodb_file_per_table because it is not active for tables created before it was enabled
							$sums[$key] += ($status["Engine"] != "InnoDB" || $key != "Data_free" ? idx($status, $key) : 0);
						}
					}
					foreach ($columns as $key => $column) {
						$id = " id='$key-" . h($name) . "'";
						echo ($column[1]
							? "<td align='right'>" . ($key == "Index_length" && $status["invalid_index"] ? "<span class='error'>INVALID</span> " : "")
								. "<a href='" . h(ME . "$column[1]=") . url_escape($name) . "'$id title='$column[2]'>" . format_status($status, $key) . "</a>"
							: "<td$id>" . h(idx($status, $key, '?')) . ($key == "Comment" && $status["Error"] ? " <span class='error'>" . h($status["Error"]) . "</span>" : "")
						);
					}
					$tables++;
				}
				echo "\n";
			}

			echo "<tr><td class='hover'><th class='sticky'>" . lang(287, count($tables_list));
			echo ($columns["Engine"] ? "<td>" . h(JUSH == "sql" ? get_val("SELECT @@default_storage_engine") : "") : "");
			echo ($columns["Collation"] ? "<td>" . h(db_collation(DB, $collations)) : '');
			if ($full && function_exists('Adminer\db_status')) {
				$sums = db_status();
			}
			foreach ($sums as $key => $sum) {
				echo ($columns[$key] ? "<td align='right' id='sum-$key'>" . ($full ? adminer()->formatSizeValue($sum) : "") : "");
			}
			echo "\n";

			echo "</table>\n";
			echo ($full ? '' : script("ajaxSetHtml('" . js_escape(ME) . "script=db');"));
			echo "</div>\n";
			if (!information_schema(DB)) {
				$vacuum = "<input type='submit' value='" . lang(313) . "'" . on_help("VACUUM") . "> ";
				$optimize = "<input type='submit' name='optimize' value='" . lang(314) . "'" . on_help(JUSH == "sql" ? "OPTIMIZE TABLE" : "VACUUM ANALYZE") . "> ";
				$print = (JUSH == "sqlite" ? $vacuum . "<input type='submit' name='check' value='" . lang(315) . "'" . on_help("PRAGMA integrity_check") . "> "
				: (JUSH == "pgsql" ? $vacuum . $optimize
				: (JUSH == "mssql" ? "<input type='submit' name='check' value='" . lang(315) . "'" . on_help("DBCC CHECKTABLE") . "> "
				: (JUSH == "sql" ? "<input type='submit' value='" . lang(316) . "'" . on_help("ANALYZE TABLE") . "> "
					. $optimize
					. "<input type='submit' name='check' value='" . lang(315) . "'" . on_help("CHECK TABLE") . "> "
					. "<input type='submit' name='repair' value='" . lang(317) . "'" . on_help("REPAIR TABLE") . "> "
				: ""))))
				. (function_exists('Adminer\truncate_tables')
					? "<input type='submit' name='truncate' value='" . lang(318) . "'" . confirm()
						. on_help(JUSH == "sqlite" ? "DELETE" : "TRUNCATE" . (JUSH == "pgsql" ? "" : " TABLE")) . "> "
					: "")
				. (function_exists('Adminer\drop_tables') ? "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm() . on_help("DROP TABLE") . ">" : "");
				echo ($print ? "<div class='footer'><div>\n<fieldset><legend>" . lang(154) . " <span id='selected'></span></legend><div>$print\n</div></fieldset>\n" : "");

				$databases = (support("scheme") ? adminer()->schemas() : adminer()->databases());
				if (count($databases) != 1 && function_exists('Adminer\move_tables')) {
					echo "<fieldset><legend>" . lang(319) . " <span id='selected3'></span></legend><div>";
					$db = (isset($_POST["target"]) ? $_POST["target"] : (support("scheme") ? $_GET["ns"] : DB));
					echo ($databases ? html_select("target", $databases, $db) : '<input name="target" value="' . h($db) . '" autocapitalize="off">');
					echo "</label> <input type='submit' name='move' value='" . lang(141) . "'>";
					echo (support("copy") ? " <input type='submit' name='copy' value='" . lang(29) . "'> " . checkbox("overwrite", 1, $_POST["overwrite"], lang(320)) : "");
					echo "</div></fieldset>\n";
				}
				echo "<input type='hidden' name='all' value=''" . on('click', 'countTables', $tables) . ">\n"; // used by trCheck()
				echo input_token();
				echo "</div></div>\n";
			}
			echo "</form>\n";
			echo script("tableCheck();");
		}

		echo (function_exists('Adminer\alter_table') ? "<p class='links hover'><a href='" . h(ME) . "create='>" . lang(92) . "</a>\n" : '');
		echo (support("view") ? "<a href='" . h(ME) . "view='>" . lang(93) . "</a>\n" : "");
		echo "</div>\n";

		if (support("routine")) {
			echo "<div>\n";
			echo "<h3 id='routines'>" . lang(87) . "</h3>\n";
			$routines = routines();
			if ($routines) {
				echo "<table class='odds'>\n";
				echo '<thead><tr><th>' . lang(219) . '<th>' . lang(65) . '<th>' . lang(257) . "<td class='hover'><tbody>\n";
				foreach ($routines as $i => $row) {
					$id = "routine-$i";
					$name = ($row["SPECIFIC_NAME"] == $row["ROUTINE_NAME"] ? "" : "&name=" . url_escape($row["ROUTINE_NAME"])); // not computed on the pages to be able to print the header first
					echo '<tr>';
					echo "<th id='$id'><a href=\"" . h(ME . ($row["ROUTINE_TYPE"] != "PROCEDURE" ? 'callf=' : 'call=') . url_escape($row["SPECIFIC_NAME"]) . $name) . '"'
						. ' title="' . ($row["DTD_IDENTIFIER"] == "trigger" ? lang(169) : lang(229)) . '">' . h($row["ROUTINE_NAME"]) . '</a>'
					;
					echo '<td>' . h($row["ROUTINE_TYPE"]);
					echo '<td>' . h($row["DTD_IDENTIFIER"]);
					echo '<td class="hover"><a href="' . h(ME . ($row["ROUTINE_TYPE"] != "PROCEDURE" ? 'function=' : 'procedure=') . url_escape($row["SPECIFIC_NAME"]) . $name) . '"'
						. " id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . "</a>";
				}
				echo "</table>\n";
			}
			echo '<p class="links hover">'
				. (support("procedure") ? '<a href="' . h(ME) . 'procedure=">' . lang(256) . '</a>' : '')
				. '<a href="' . h(ME) . 'function=">' . lang(255) . "</a>\n"
			;
			echo "</div>\n";
		}

		if (support("sequence")) {
			echo "<div>\n";
			echo "<h3 id='sequences'>" . lang(88) . "</h3>\n";
			// not information_schema.sequences which omits the sequences of identity columns
			$sequences = get_vals("SELECT relname FROM pg_class WHERE relkind = 'S' AND relnamespace = " . driver()->nsOid . " ORDER BY relname");
			if ($sequences) {
				echo "<table class='odds'>\n";
				echo "<thead><tr><th>" . lang(219) . "<tbody>\n";
				foreach ($sequences as $val) {
					echo "<tr><th><a href='" . h(ME) . "sequence=" . url_escape($val) . "'>" . h($val) . "</a>\n";
				}
				echo "</table>\n";
			}
			echo "<p class='links hover'><a href='" . h(ME) . "sequence='>" . lang(262) . "</a>\n";
			echo "</div>\n";
		}

		if (support("type")) {
			echo "<div>\n";
			echo "<h3 id='user-types'>" . lang(0) . "</h3>\n";
			$user_types = types();
			if ($user_types) {
				echo "<table class='odds'>\n";
				echo "<thead><tr><th>" . lang(219) . "<tbody>\n";
				foreach ($user_types as $val) {
					echo "<tr><th><a href='" . h(ME) . "type=" . url_escape($val) . "'>" . h($val) . "</a>\n";
				}
				echo "</table>\n";
			}
			echo "<p class='links hover'><a href='" . h(ME) . "type='>" . lang(267) . "</a>\n";
			echo "</div>\n";
		}

		if (support("event")) {
			echo "<div>\n";
			echo "<h3 id='events'>" . lang(89) . "</h3>\n";
			$rows = get_rows("SHOW EVENTS");
			if ($rows) {
				echo "<table>\n";
				echo "<thead><tr><th>" . lang(219) . "<th>" . lang(321) . "<th>" . lang(247) . "<th>" . lang(248) . "<td class='hover'><tbody>\n";
				foreach ($rows as $i => $row) {
					$id = "event-$i";
					echo "<tr>";
					echo "<th id='$id'>" . h($row["Name"]);
					echo "<td>" . ($row["Execute at"]
						? lang(322) . "<td>" . h($row["Execute at"])
						: lang(249) . " " . h($row["Interval value"]) . " " . h($row["Interval field"]) . "<td>" . h($row["Starts"]));
					echo "<td>" . h($row["Ends"]);
					echo '<td class="hover"><a href="' . h(ME) . 'event=' . url_escape($row["Name"]) . "\" id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . '</a>';
				}
				echo "</table>\n";
				$event_scheduler = get_val("SELECT @@event_scheduler");
				if ($event_scheduler && $event_scheduler != "ON") {
					echo "<p class='error'><code class='jush-sqlset'>event_scheduler</code>: " . h($event_scheduler) . "\n";
				}
			}
			echo '<p class="links hover"><a href="' . h(ME) . 'event=">' . lang(246) . "</a>\n";
			echo "</div>\n";
		}
	} elseif (support("extension")) { // an extension belongs to the database, it only has its objects in a schema
		$extensions = get_rows("SELECT e.extname, e.extversion, n.nspname, obj_description(e.oid, 'pg_extension') AS comment
FROM pg_extension e
JOIN pg_namespace n ON n.oid = e.extnamespace
ORDER BY e.extname"); // not extnamespace::regnamespace which needs PostgreSQL 9.5
		if ($extensions) {
			echo "<div>\n";
			echo "<h3 id='extensions'>" . lang(94) . "</h3>\n";
			echo "<table class='odds'>\n";
			echo "<thead><tr><th>" . lang(219) . "<th>" . lang(323) . "<th>" . lang(16) . "<th>" . lang(66) . "<tbody>\n";
			foreach ($extensions as $row) {
				echo "<tr><th><code class='jush-pgsqlext'>" . h($row["extname"]) . "</code>"; // JUSH links the contrib modules to the documentation and the rest to PGXN
				echo "<td>" . h($row["extversion"]);
				echo "<td><a href='" . h(substr(ME, 0, -1) . url_escape($row["nspname"])) . "'>" . h($row["nspname"]) . "</a>"; // ME ends with ns=& on this page
				echo "<td>" . h($row["comment"]);
				echo "\n";
			}
			echo "</table>\n";
			echo "</div>\n";
		}
	}
}

}

// each page calls its own page_header(), if the footer should not be called then the page exits
page_footer();

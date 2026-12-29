<?php
/**
 * Redaction: removes secrets from free text and data before they are returned to an agent or written to a log.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

defined( 'ABSPATH' ) || exit;

/**
 * The redaction helper. Pure functions: no WordPress state and no I/O.
 *
 * Redaction is best-effort pattern matching. It reduces the chance that a secret leaks into output or a log, and
 * it cannot guarantee that none does. A secret in a shape that no rule knows, such as a short password in a sentence
 * with no label, can pass through. Callers must therefore still avoid collecting secrets in the first place, and must
 * not return whole logs or request bodies. Redaction errs toward over-redaction: a key that merely contains a
 * sensitive word is treated as sensitive, and a matching string of letters and digits is masked.
 *
 * What text() masks: HTTP Authorization and Cookie header values; URL userinfo, up to the last @ before the host;
 * authentication schemes (Basic, Bearer, Negotiate, Digest) wherever they appear, including a Basic, Bearer or
 * Negotiate token of 8 or more letters with an upper-case letter in it, unless it is a plain word such as
 * Authentication or Credentials (a sensitive key name after the scheme word, followed by a separator, is left to the
 * key rule); sensitive query, form, JSON, PHP array-dump and serialized key/value pairs, with bracketed and
 * collection values masked whole, and an array group with a space before its bracket as one value; keys in quotes,
 * backslash-escaped quotes included, after any character; values under a backslash-escaped quote, masked to the same
 * escaped quote (up to eight backslashes in front of it, which covers JSON nested three levels deep) or to the end of
 * their line when unclosed; unquoted values, which run past a comma, semicolon or closing parenthesis that is not
 * followed by whitespace, and take in a quoted or bracketed group that is glued to them; a value that runs over a key
 * (a separator follows it, or it ends in one) also masks the value after that separator; key names of up to 255
 * characters, with a leading digit allowed, and a longer run of key characters, wherever
 * it starts, treated as sensitive; compound key names such as passcode, authkey, privkey and privatekey; the cookies
 * WordPress uses for a session, wherever their name appears in a key; JSON Web Tokens; PEM private-key blocks;
 * password hashes (phpass, bcrypt, WordPress bcrypt, argon2 and crypt); GitHub, AWS, Slack, Stripe, Google, GitLab,
 * Twilio, Mailgun, SendGrid, npm, Hugging Face, OpenAI and Anthropic tokens; WordPress application passwords, with
 * spaces or other single separators; the value of a define() constant whose name is sensitive, including values with
 * quotes; long opaque strings of letters and digits (32 characters or more); payment card numbers that pass the Luhn
 * check (as [card]); the database user and host in connection errors, each in single, double or backtick quotes (any
 * characters but that quote) or unquoted; and email addresses, including internationalised domains (replaced with an
 * email marker, because they are personal data in logs). var_dump string, int and float values under a sensitive key
 * are masked, whether the value is on the key's line or the next: a string's byte count is read, and when it does not
 * fit its line, the rest of that line is masked; an int, float or double is masked when its content is a number that
 * ends its line, and otherwise the rest of that line is masked. A quoted value on the line after a sensitive key is masked
 * when nothing but closing punctuation (, ; ) } ]) follows it on its line, or when a separator ends its line: the line
 * break is then kept, and a chain of such key lines is masked to its end. The line break between the key and the value
 * is one line break only (a blank line between them is the limit of that rule, and nothing is masked). That rule has
 * one side effect that remains: a line that consists of one quoted string, after a line that ends in a sensitive key
 * and a separator, is masked, even in ordinary log text. The first var_dump pass reads the raw text, carriage returns
 * included. Every other rule runs after control characters, carriage returns included, and ANSI escape sequences are
 * removed.
 *
 * Known not caught, so callers must not rely on the rules for these:
 * - an unlabelled short password in free text, such as "the password is hunter2";
 * - text glued after a bracketed value, such as password=(a b)tail, which leaves tail;
 * - the values inside an array or object nested under a sensitive key in var_dump output, which have their own keys;
 * - an unquoted value on the line after its key, such as a word after "Password:" on the next line;
 * - a var_dump string whose printed length is wrong and whose value has a line break (only the first line is masked);
 * - a control character inside a var_dump key header together with a value that has a line break: the raw pass does not
 *   match the header, and after cleanup the printed length is off, so only the first line is masked;
 * - a string(N) label with more than 20 digits in N, which is not read as a label;
 * - a quoted value on the line after a sensitive key that has other text after it on its line, such as "password:" then
 *   "abc" tail (the rule does not apply there, as on main);
 * - a secret under a key in a non-Latin script, or under a key with look-alike or zero-width characters;
 * - a key whose name is URL-encoded (password%3D);
 * - a key name that contains none of the sensitive words or fragments;
 * - an unquoted value with a space in it: only the part before the space is masked;
 * - a define() constant or serialized key whose name is longer than 255 characters;
 * - a password given to curl with -u user:pass, or any other command-line form without a key;
 * - base64 of user:pass without a scheme name in front of it;
 * - the short lines of a PGP private key block, which are not in the PEM form the block rule matches;
 * - a secret that is shorter than 32 characters and has no label, prefix or known shape;
 * - phone numbers and IP addresses, which are not masked by design.
 *
 * Failure: text() never returns the original text when a rule cannot run. If a regular expression fails, it returns
 * MASK for the whole string. Every pattern is written to run in linear time on hostile input: bounded repetitions, no
 * nested quantifiers, and possessive matching where a run could otherwise backtrack. A key and its value are found in
 * two steps. A key that is not sensitive is passed over, and the search goes on from its separator. A sensitive
 * value runs over the parts glued to it, so a pair glued after a comma is masked with it (abc,token=x is one value). A
 * value that runs over a key (abc;token = x, abc,token: x) has the value after that separator masked too. A serialized pair keeps its s:N length
 * label as it was: the masked value no longer has that length, and the label is not a secret, so it is not recomputed.
 */
final class Redactor {

	/**
	 * Replacement for a masked secret.
	 */
	public const MASK = '[redacted]';

	/**
	 * Replacement for an email address.
	 */
	public const EMAIL_MASK = '[email]';

	/**
	 * Replacement for a payment card number.
	 */
	public const CARD_MASK = '[card]';

	/**
	 * Deepest nesting value() walks. Anything deeper is replaced with MASK.
	 */
	public const MAX_DEPTH = 20;

	/**
	 * Words that make a key sensitive when they appear as a whole word after splitting the key.
	 */
	private const KEY_WORDS = array(
		'password',
		'passwd',
		'pwd',
		'pw',
		'pswd',
		'pass',
		'passphrase',
		'secret',
		'token',
		'auth',
		'authorization',
		'credential',
		'cookie',
		'session',
		'sessid',
		'sid',
		'nonce',
		'salt',
		'signature',
		'sig',
		'sas',
		'apikey',
		'private',
		'key',
		'hash',
		'dsn',
		'connstr',
		'jwt',
		'bearer',
		'otp',
		'totp',
		'mfa',
		'recovery',
		'license',
		'licence',
	);

	/**
	 * Fragments that make a key sensitive anywhere in it. Only long, distinctive words are used, so that short words
	 * do not match inside ordinary names.
	 */
	private const KEY_FRAGMENTS = array(
		'password',
		'passwd',
		'secret',
		'token',
		'credential',
		'authorization',
		'apikey',
		'cookie',
		'signature',
		'sessionid',
		'sessid',
		'nonce',
		'passphrase',
		'passcode',
		'authkey',
		'accesskey',
		'privatekey',
		'privkey',
		'connstr',
		'connectionstring',
	);

	/**
	 * The name of a cookie that WordPress uses for a session. Its whole value is masked, the user name included.
	 */
	private const COOKIE_NAME = '~(?:wordpress_logged_in_|wordpress_sec_|wp-settings-|wordpress_test_cookie)~i';

	/**
	 * A double-quoted string, with backslash escapes. Possessive, so it is linear.
	 */
	private const DQ = '"(?:[^"\\\\\r\n]|\\\\.)*+"';

	/**
	 * A single-quoted string, with backslash escapes. Possessive, so it is linear.
	 */
	private const SQ = '\'(?:[^\'\\\\\r\n]|\\\\.)*+\'';

	/**
	 * The longest key name the key pattern reads in full. A longer run of key characters is still a key, and is treated
	 * as sensitive, so its value is masked.
	 */
	private const MAX_KEY_LENGTH = 255;

	/**
	 * A key, found first and on its own. Groups: 1 quote that opens the key (or ''; a backslash-escaped quote, as in a
	 * JSON string inside a JSON string, is allowed), 2 key, 3 optional closing bracket of a PHP array key (or ''),
	 * 4 separator. The key's closing quote is group 1 again. A key starts after a character that is not a key character.
	 * The first branch reads a key of up to MAX_KEY_LENGTH characters. The second branch reads a longer run, and starts
	 * only where the run starts (no key character before it, not even . or -), so each run is scanned once.
	 */
	private const KEY = '~(?|(?:(?<![A-Za-z0-9_])|(?=\\\\{0,8}["\']))(\\\\{0,8}["\']|)([A-Za-z0-9_][A-Za-z0-9_.\-]{0,254}+)'
		. '|(?:(?<![A-Za-z0-9_.\-])|(?=\\\\{0,8}["\']))(\\\\{0,8}["\']|)([A-Za-z0-9_.\-]{256,}+))\1(\]?)([ \t]*(?:=>|=|:)[ \t]*)~';

	/**
	 * A backslash-escaped quote that opens a value, as in a JSON string inside a JSON string.
	 */
	private const ESCAPED_OPENER = '~\G\\\\{1,8}["\']~';

	/**
	 * The parts of an unquoted value under a sensitive key. The value is a run of parts with nothing between them. BARE
	 * is plain text. A comma, semicolon or closing parenthesis is part of it unless whitespace or the end of the text
	 * follows. It stops at whitespace, &, a quote, a backslash, a bracket or a brace. BACKSLASHES is a backslash run
	 * that does not open an escaped quote. QUOTED is a double or single quoted string (a quote with no closing quote runs
	 * to the end of the line). BRACKET is a bracketed group, which runs to its closing bracket or to the end of the line.
	 * A backslash-escaped quote is a part of its own (value_item()), because its closer depends on its length. Every
	 * part consumes at least one character, and no two parts overlap, so the walk is linear.
	 */
	private const VALUE_BARE = '~\G(?:[^\s&;,\'"\\\\\[\](){}]|[,;)](?=\S))++~';

	/**
	 * The separator after a key that a value swallowed, with the spaces and tabs around it. The key may end in a closing
	 * quote or bracket (token"=, token] =>), which the key pattern also allows. Used by swallowed_key_at().
	 */
	private const SWALLOWED_SEPARATOR = '~\G(?:\\\\{0,8}["\'])?\]?[ \t]*+(?:=>|=|:)[ \t]*+~';

	private const VALUE_BACKSLASHES = '~\G\\\\++~';

	private const VALUE_QUOTED = '~\G(?:' . self::DQ . '|' . self::SQ . '|["\'][^\r\n]*+)~';

	private const VALUE_BRACKET = '~\G(?:(?:(?i:array)[ \t]*+)?+\((?:[^()\r\n]++|\([^()\r\n]*+\))*+\)|\[(?:[^\[\]\r\n]++|\[[^\[\]\r\n]*+\])*+\]|\{(?:[^{}\r\n]++|\{[^{}\r\n]*+\})*+\}|[\[({][^\r\n]*+)~';

	/**
	 * Words that may follow Basic, Bearer or Negotiate in log text and are not a credential, although they are 8 or
	 * more letters with an upper-case letter. Compared in lower case.
	 */
	private const SCHEME_PLAIN_WORDS = array(
		'authentication',
		'authorization',
		'authorisation',
		'credentials',
		'negotiation',
		'transport',
		'provider',
		'challenge',
		'required',
		'response',
		'username',
		'password',
	);

	/**
	 * A define() of a constant with a value. Groups: 1 prefix, 2 quote of the name, 3 name, 4 separator, 5 the value
	 * with its quotes.
	 */
	private const DEFINE = '~(\bdefine\(\s{0,8})([\'"])([A-Za-z0-9_]{1,255})\2(\s{0,8},\s{0,8})(' . self::DQ . '|' . self::SQ . ')~i';

	/**
	 * A serialized pair with a string value. Groups: 1 the key and the value's opening, 2 key, 3 value, 4 closing.
	 */
	private const SERIALIZED = '~(s:\d{1,10}:"([A-Za-z0-9_.\-]{1,255})";s:\d{1,10}:")((?:[^"\\\\\r\n]|\\\\.)*+)(";)~';

	/**
	 * A var_dump key with its separator: ["name"] or ['name'], or a property form such as ["name":protected],
	 * ["name":private] or ["name":"Class":private]; then =>, then spaces and tabs and at most one line break. Group 1 is
	 * the quote, group 2 the name. Every repetition is bounded, so it is linear.
	 */
	private const VAR_DUMP_KEY = '~\[(["\'])([A-Za-z0-9_.\-]{1,255})\1(?::(?:protected|private|"[^"\r\n]{1,255}":private))?\][ \t]*+=>[ \t]{0,64}+(?:\r?\n[ \t]{0,256}+)?+~';

	/**
	 * The label of a var_dump string at an offset: string(N) " with N of 1 to 20 digits. Group 1 is N. A count too large for an
	 * int saturates when it is cast, and then never fits its line, so the line is masked.
	 */
	private const VAR_DUMP_STRING = '~\Gstring\((\d{1,20})\) "~';

	/**
	 * A var_dump int, float or double label at an offset, up to and including its opening parenthesis. Group 1 is the label.
	 */
	private const VAR_DUMP_NUMBER = '~\G((?:int|float|double)\()~';

	/**
	 * The content of a number label that is read as a number: a strictly numeric run of 1 to 64 characters, or the
	 * mask an earlier pass put there, then its closing parenthesis and nothing but spaces and tabs to the line end.
	 */
	private const VAR_DUMP_NUMBER_VALUE = '~\G(?:[-+0-9.eEINFA]{1,64}+|\[redacted\])\)(?=[ \t]*+(?:\r?\n|\z))~';

	/**
	 * What may follow the closing quote of a var_dump string: spaces and tabs, then a line break or the end of the text.
	 */
	private const VAR_DUMP_LINE_END = '~\G[ \t]*+(?:\r?\n|\z)~';

	/**
	 * The rest of a line, from an offset.
	 */
	private const LINE_REST = '~\G[^\r\n]*+~';

	/**
	 * The line break between a key and a value on the next line, with the spaces and tabs around it. One line break
	 * only: a blank line between them does not match.
	 */
	private const NEXT_LINE = '~\G[ \t]{0,64}+\r?\n[ \t]{0,256}+~';

	/**
	 * What must follow a quoted value that starts on the next line, or that is chained, for the rule to apply at all. Either
	 * (a) closing punctuation only, then the end of the line: spaces and tabs, up to 16 of , ; ) } ], spaces and tabs, then
	 * a line break or the end of the text; or (b) a separator that ends the line, which continues the chain: spaces and
	 * tabs, a separator (=> = :), spaces and tabs, then a line break or the end of the text. Any other text after the value
	 * on its line means the rule does not apply, and the walker goes on as it did before the rule existed.
	 */
	private const AFTER_QUOTED = '~\G(?:[ \t]*+[,;)}\]]{0,16}+[ \t]*+(?:\r?\n|\z)|[ \t]*+(?:=>|=|:)[ \t]*+(?:\r?\n|\z))~';

	/**
	 * A database user name in a connection error: single, double or backtick quoted (any character but its own quote,
	 * up to 128 characters), or unquoted (no whitespace, quotes, backticks or @).
	 */
	private const DATABASE_NAME = '(?:\'[^\'\r\n]{1,128}\'|"[^"\r\n]{1,128}"|`[^`\r\n]{1,128}`|[^\s\'"`@\r\n]{1,128})';

	/**
	 * A database host in a connection error, in the same forms as DATABASE_NAME, up to 255 characters.
	 */
	private const DATABASE_HOST = '(?:\'[^\'\r\n]{1,255}\'|"[^"\r\n]{1,255}"|`[^`\r\n]{1,255}`|[^\s\'"`@\r\n]{1,255})';

	/**
	 * A UUID, which is kept even though it is a long run of letters, digits and hyphens.
	 */
	private const UUID = '~\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z~i';

	/**
	 * A host name after a resolver or database message, up to 255 characters. It is counted in characters, not bytes,
	 * so the limit never falls inside a multi-byte character.
	 */
	private const HOST = '(?:[^\s\'"\x80-\xff]|[\xc2-\xf4][\x80-\xbf]{1,3}+){1,255}+';

	/**
	 * An ANSI escape sequence: a control sequence, an operating system command, or a two-character escape.
	 */
	private const ANSI_SEQUENCES = '#\x1b(?:\[[0-?]*+[ -/]*+[@-~]|\][^\x07\x1b]*+(?:\x07|\x1b\\\\)|[@-Z\\\\-_])#';

	/**
	 * Control characters other than tab and newline, and the C1 controls written in UTF-8.
	 */
	private const CONTROL_CHARACTERS = '~[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]~';

	/**
	 * The words that make a key sensitive, as the redactor uses them (KEY_WORDS). Read-only: a rule that must agree with the redactor on which
	 * names are secret (update-option's hard-coded blocks) reads the list here, so the two cannot drift apart.
	 *
	 * @return string[]
	 */
	public static function key_words(): array {
		return self::KEY_WORDS;
	}

	/**
	 * Returns the text with every recognised secret replaced by MASK, with control characters and ANSI escape sequences
	 * removed, and with invalid UTF-8 removed.
	 *
	 * The result is always valid UTF-8. Any failure returns MASK for the whole string.
	 *
	 * @param string $text Text to redact, for example a log message or a header block.
	 * @return string Redacted text.
	 */
	public static function text( string $text ): string {
		try {
			return self::valid_utf8( self::redact( $text ) );
		} catch ( \Throwable ) {
			return self::MASK;
		}
	}

	/**
	 * Whether a key names a value that must be hidden: a password, token, key, cookie, session or similar.
	 *
	 * The key is split on non-alphanumeric characters and camelCase boundaries, and each part is compared with a
	 * list of words (matching a plural too). A few long words are also matched anywhere in the key, and the names of
	 * WordPress session cookies always are. The check is case-insensitive. Over-redaction is the safe direction:
	 * "key_count" is sensitive because it contains the word "key", while "keyword", "monkey" and "author" are not.
	 *
	 * @param string $key Key name: an array key, a query parameter, a header or a constant name.
	 * @return bool True if values under this key must be masked.
	 */
	public static function is_sensitive_key( string $key ): bool {
		if ( 1 === preg_match( self::COOKIE_NAME, $key ) ) {
			return true;
		}

		$words = preg_split( '/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $key, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) ) {
			return true;
		}

		foreach ( $words as $word ) {
			$word = strtolower( $word );
			if ( in_array( $word, self::KEY_WORDS, true ) ) {
				return true;
			}
			if ( str_ends_with( $word, 's' ) && in_array( substr( $word, 0, -1 ), self::KEY_WORDS, true ) ) {
				return true;
			}
		}

		$compact = preg_replace( '/[^A-Za-z0-9]/', '', $key );
		if ( ! is_string( $compact ) ) {
			return true;
		}
		$compact = strtolower( $compact );
		foreach ( self::KEY_FRAGMENTS as $fragment ) {
			if ( str_contains( $compact, $fragment ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Redacts a value of any shape. Arrays are walked. Values under a sensitive key become MASK whatever their type.
	 * Strings go through text(). Objects are cast to arrays. Scalars and null pass through. Anything else, and any
	 * value nested deeper than MAX_DEPTH, becomes MASK. Never throws.
	 *
	 * @param mixed $value Value to redact.
	 * @param int   $depth Current nesting level. Callers leave this at 0.
	 * @return mixed The redacted value, with the same shape where it can keep one.
	 */
	public static function value( mixed $value, int $depth = 0 ): mixed {
		try {
			if ( $depth > self::MAX_DEPTH ) {
				return self::MASK;
			}

			if ( is_string( $value ) ) {
				return self::text( $value );
			}

			if ( is_object( $value ) ) {
				return self::value( (array) $value, $depth + 1 );
			}

			if ( is_array( $value ) ) {
				$redacted = array();
				foreach ( $value as $key => $child ) {
					if ( self::is_sensitive_key( (string) $key ) ) {
						$redacted[ $key ] = self::MASK;
						continue;
					}
					$redacted[ $key ] = self::value( $child, $depth + 1 );
				}

				return $redacted;
			}

			if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
				return $value;
			}

			return self::MASK;
		} catch ( \Throwable ) {
			return self::MASK;
		}
	}

	/**
	 * Applies every rule, in order. Throws if a regular expression fails, so text() can return MASK.
	 *
	 * @param string $text Text to redact.
	 * @return string Redacted text.
	 */
	private static function redact( string $text ): string {
		// First, on the raw text: a var_dump string's byte count is right only before the control characters, ANSI
		// sequences and invalid UTF-8 are removed below. The patterns are byte patterns, so raw bytes are read as they are.
		$text = self::var_dump_values( $text );
		$text = self::valid_utf8( $text );
		$text = self::replace( self::ANSI_SEQUENCES, '', $text );
		$text = self::replace( self::CONTROL_CHARACTERS, '', $text );

		// Multi-line blocks first, so that their contents are not half-matched by the single-line rules.
		$text = self::replace( '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----(?:[A-Za-z0-9+\/=:,\s]|-(?!----))*+(?:-----END [A-Z0-9 ]*PRIVATE KEY-----)?/', self::MASK, $text );

		// Header values: the whole value after the header name is masked, whatever its scheme.
		$text = self::replace( '/(\bAuthorization[ \t]*:[ \t]*)[^\r\n]*/i', '${1}' . self::MASK, $text );
		$text = self::replace( '/(\b(?:Set-)?Cookie[ \t]*:[ \t]*)[^\r\n]*/i', '${1}' . self::MASK, $text );

		// URL userinfo: scheme://user:pass@host and scheme://token@host become scheme://[redacted]@host. A userinfo with a colon holds
		// no slash or space, and ends at the last @ before the first slash or space, so ? and # may be in a password. A userinfo with
		// no colon (a bare token) may not hold ?, # or a slash, so an address in a query (?email=bob@corp.com) is not taken for it.
		// A possessive run cannot find the last @, so the alternation consumes an @ only when another @ follows before any slash or space.
		$text = self::replace( '~(\b[a-z][a-z0-9+.\-]{0,15}:\/\/)(?:(?=[^\s\/@]*?:)(?:[^\s\/@]|@(?=[^\s\/@]*+@))*+|[^\s\/@?#]*+)@~i', '${1}' . self::MASK . '@', $text );

		$text = self::replace( '/(?<![A-Za-z0-9_\-])eyJ[A-Za-z0-9_\-]{4,1024}\.[A-Za-z0-9_\-]{4,1024}\.[A-Za-z0-9_\-]{0,1024}/', self::MASK, $text );

		// Authentication schemes outside a header: a credential-shaped token, or the rest of a Digest parameter list.
		$text = self::replace( '#\b(?:Basic|Bearer|Negotiate)[ \t]++(?=[A-Za-z0-9+\/._~=\-]*?[0-9+\/=._~])[A-Za-z0-9+\/._~\-]{8,1024}+=*+#i', self::MASK, $text );
		// A token of 8 or more letters with an upper-case letter (mixed or all upper case), unless it is a plain word
		// (scheme_token()), or when it is a sensitive key name followed by a separator, which the key rule handles.
		$text = self::replace_callback( '#\b(?i:Basic|Bearer|Negotiate)[ \t]++(?=[A-Za-z]*?[A-Z])([A-Za-z]{8,}+)(?![A-Za-z0-9+\/._~=\-])(?=(\\\\{0,8}["\']?\]?[ \t]*+(?:=>|[=:]))|)#', array( self::class, 'scheme_token' ), $text );
		$text = self::replace( '~\bDigest[ \t]++(?=[A-Za-z]{1,32}=)[^\r\n]++~i', self::MASK, $text );

		foreach ( self::token_patterns() as $pattern ) {
			$text = self::replace( $pattern, self::MASK, $text );
		}

		// Password hashes: phpass, bcrypt (also WordPress's wp-prefixed bcrypt), argon2 and crypt.
		$text = self::replace( '~\$[PH]\$[./0-9A-Za-z]{20,64}+~', self::MASK, $text );
		$text = self::replace( '~\$(?:wp\$)?2[aby]\$[0-9]{2}\$[./0-9A-Za-z]{40,60}+~', self::MASK, $text );
		$text = self::replace( '~\$argon2(?:i|d|id)\$[A-Za-z0-9+\/=$,._\-]{10,300}+~', self::MASK, $text );
		$text = self::replace( '~\$[1562]\$[./0-9A-Za-z=,$]{11,200}+~', self::MASK, $text );

		// Database user and host in connection errors, in the forms MySQL, PDO and the resolver print.
		$text = self::replace( "~(\\bserver host )'[^'\\r\\n]{1,255}'~i", "\${1}'" . self::MASK . "'", $text );
		$text = self::replace( "~(\\bMySQL server on )'[^'\\r\\n]{1,255}'~", "\${1}'" . self::MASK . "'", $text );
		$text = self::replace( '~(\bgetaddrinfo for )' . self::HOST . '~i', '${1}' . self::MASK, $text );
		$text = self::replace( '~(\bgetaddrinfo failed(?: for|:)? )(?=[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+)' . self::HOST . '~i', '${1}' . self::MASK, $text );

		// WordPress application passwords: 24 characters, or six groups of four separated by one space or other mark.
		$text = self::replace( '/(?<![A-Za-z0-9])[A-Za-z0-9]{24}(?![A-Za-z0-9])/', self::MASK, $text );
		$text = self::replace( '/(?<![A-Za-z0-9])[A-Za-z0-9]{4}(?:[ ._\-:|][A-Za-z0-9]{4}){5}(?![A-Za-z0-9])/', self::MASK, $text );

		$text = self::replace_callback( self::DEFINE, array( self::class, 'define_pair' ), $text );
		$text = self::replace_callback( self::SERIALIZED, array( self::class, 'serialized_pair' ), $text );
		$text = self::var_dump_values( $text );
		$text = self::key_values( $text );

		// Database accounts run after the key pass, so that a key/value pair written inside one (token:abc@host) is masked as a pair.
		$text = self::replace_callback( '~(\bfor user )(' . self::DATABASE_NAME . ')@(' . self::DATABASE_HOST . ')~', array( self::class, 'database_account' ), $text );

		// Payment cards: 13 to 19 digits, optionally separated by single spaces or dashes, that pass the Luhn check.
		$text = self::replace_callback( '/(?<![0-9])[0-9](?:[ \-]?[0-9]){12,18}+(?![0-9])/', array( self::class, 'card' ), $text );

		$text = self::replace( '/(?<![\pL\pN._%+\-])[\pL\pN._%+\-]{1,64}+@[\pL\pN.\-]{1,255}\.(?:xn--[\pL\pN\-]{1,59}+|\pL{2,24}+)/u', self::EMAIL_MASK, $text );

		// Long opaque strings: masked only when they mix letters and digits, which secrets do and words and paths do not.
		return self::replace_callback( '/[A-Za-z0-9+\/=_\-]{32,}/', array( self::class, 'opaque_run' ), $text );
	}

	/**
	 * Token formats with a known prefix or length. Each is bounded so that it runs in linear time.
	 *
	 * @return string[]
	 */
	private static function token_patterns(): array {
		return array(
			'/(?<![A-Za-z0-9_])gh[pousr]_[A-Za-z0-9]{10,255}/',
			'/(?<![A-Za-z0-9_])github_pat_[A-Za-z0-9_]{10,255}/',
			'/(?<![A-Za-z0-9])(?:AKIA|ASIA)[A-Z0-9]{16}(?![A-Za-z0-9])/',
			'/(?<![A-Za-z0-9])xox[baprs]-[A-Za-z0-9\-]{10,255}/',
			'/(?<![A-Za-z0-9])(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{8,255}/',
			'/(?<![A-Za-z0-9_\-])AIza[0-9A-Za-z_\-]{35}(?![0-9A-Za-z_\-])/',
			'/(?<![A-Za-z0-9_])glpat-[A-Za-z0-9_\-]{20,255}/',
			'/(?<![A-Za-z0-9_])whsec_[A-Za-z0-9]{24,255}/',
			'/(?<![A-Za-z0-9])(?:SK|AC)[0-9a-fA-F]{32}(?![0-9A-Za-z])/',
			'/(?<![A-Za-z0-9_\-])key-[0-9a-zA-Z]{32}(?![0-9A-Za-z])/',
			'/(?<![A-Za-z0-9_])SG\.[A-Za-z0-9_\-]{10,255}\.[A-Za-z0-9_\-]{10,255}/',
			'/(?<![A-Za-z0-9_])npm_[A-Za-z0-9]{20,255}/',
			'/(?<![A-Za-z0-9_])hf_[A-Za-z0-9]{30,255}/',
			'/(?<![A-Za-z0-9])sk-[A-Za-z0-9_\-]{20,255}/',
		);
	}

	/**
	 * Masks the values of var_dump output under a sensitive key. The key is found first, and a key that is not sensitive
	 * is copied as it is. Then the value label is read (var_dump_value()). The value may be on the key's line or on the
	 * next one. The walk goes on from the end of each masked value, so no text is read twice.
	 *
	 * @param string $text Text to redact.
	 * @return string Result.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function var_dump_values( string $text ): string {
		$out = '';
		$pos = 0;

		while ( 1 === self::match_at( self::VAR_DUMP_KEY, $text, $key, $pos ) ) {
			$label = $key[0][1] + strlen( $key[0][0] );
			$out  .= substr( $text, $pos, $label - $pos );
			$pos   = $label;

			if ( self::is_sensitive_key( $key[2][0] ) ) {
				$pos = self::var_dump_value( $text, $pos, $out );
			}
		}

		return $out . substr( $text, $pos );
	}

	/**
	 * Masks the value label at an offset when it is a var_dump string, int, float or double. A string's value is the N
	 * bytes after its opening quote, and it is taken only when the byte after them is a quote, followed on that line by
	 * nothing but spaces and tabs. Otherwise the rest of the line is masked, so N is never trusted to leave text
	 * unmasked. An int, float or double is masked up to its closing parenthesis. Other types (bool, NULL, array, object,
	 * enum) are left for the other rules.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Offset where the value label starts.
	 * @param string $out  Output so far; the masked label is appended to it.
	 * @return int Offset where the walk goes on. The offset is $pos when there is no label.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function var_dump_value( string $text, int $pos, string &$out ): int {
		if ( 1 === self::match_at( self::VAR_DUMP_STRING, $text, $s, $pos ) ) {
			$value     = $pos + strlen( $s[0][0] );
			$count     = (int) $s[1][0];
			$available = strlen( $text ) - $value;

			if ( $count < $available && '"' === $text[ $value + $count ] && 1 === self::match_at( self::VAR_DUMP_LINE_END, $text, $end, $value + $count + 1 ) ) {
				$out .= $s[0][0] . self::MASK . '"';

				return $value + $count + 1;
			}

			// A value that an earlier pass has already masked (the first pass runs on the raw text, so its count was
			// right) is kept as it is, and the walk goes on after its closing quote.
			$masked = self::MASK . '"';
			if ( substr( $text, $value, strlen( $masked ) ) === $masked
				&& 1 === self::match_at( self::VAR_DUMP_LINE_END, $text, $end, $value + strlen( $masked ) ) ) {
				$out .= $s[0][0] . $masked;

				return $value + strlen( $masked );
			}

			// The count does not fit the line, so the rest of the line is masked. Text the count did not account for
			// is not left behind.
			self::match_at( self::LINE_REST, $text, $rest, $value );
			$out .= $s[0][0] . self::MASK;

			return $value + strlen( $rest[0][0] );
		}

		if ( 1 === self::match_at( self::VAR_DUMP_NUMBER, $text, $number, $pos ) ) {
			$content = $pos + strlen( $number[1][0] );

			// A strictly numeric value, or one an earlier pass has masked, is masked as int([redacted]).
			if ( 1 === self::match_at( self::VAR_DUMP_NUMBER_VALUE, $text, $value, $content ) ) {
				$out .= $number[1][0] . self::MASK . ')';

				return $content + strlen( $value[0][0] );
			}

			// Anything else under the label is not read as a number, so the rest of the line is masked, as for a string.
			self::match_at( self::LINE_REST, $text, $rest, $content );
			$out .= $number[1][0] . self::MASK;

			return $content + strlen( $rest[0][0] );
		}

		return $pos;
	}

	/**
	 * Walks the text for key/value pairs. A pair whose key is not sensitive is passed over at its separator, so the search
	 * goes on from there. A sensitive key has its value masked (mask_value()). A value runs past a comma, semicolon or
	 * closing parenthesis that is not followed by whitespace, so a pair glued after one is masked with the value. A value
	 * that runs over a key is different: when a separator follows it (abc;$token = x), or it ends in one (abc,token: x),
	 * the next value is masked as well. A value that is one quoted string keeps its quotes (an escaped quote keeps its
	 * backslashes).
	 *
	 * @param string $text Text to redact.
	 * @return string Result.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function key_values( string $text ): string {
		$out = '';
		$pos = 0;

		while ( 1 === self::match_at( self::KEY, $text, $m, $pos ) ) {
			$separator_end = $m[4][1] + strlen( $m[4][0] );
			$out          .= substr( $text, $pos, $separator_end - $pos );
			$pos           = $separator_end;

			// A key longer than MAX_KEY_LENGTH is treated as sensitive, because the pattern cannot judge its words.
			if ( strlen( $m[2][0] ) <= self::MAX_KEY_LENGTH && ! self::is_sensitive_key( $m[2][0] ) ) {
				continue;
			}

			$pos = self::mask_value( $text, $pos, $out );
		}

		return $out . substr( $text, $pos );
	}

	/**
	 * Masks the value at an offset, and every value that the value swallowed a key for (see swallowed_key_at()). The
	 * masked text is appended to $out, and the separators that were kept are copied as they are. With no value on the
	 * key's line, a quoted value on the next line is masked (next_line_value()).
	 *
	 * @param string $text Text.
	 * @param int    $pos  Offset where the value starts.
	 * @param string $out  Output so far; the masked value is appended to it.
	 * @return int Offset where the walk goes on. The offset is $pos when there is no value.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function mask_value( string $text, int $pos, string &$out ): int {
		for ( ;; ) {
			$end = self::value_span( $text, $pos, $only );
			if ( $end === $pos ) {
				return self::next_line_value( $text, $pos, $out );
			}

			$swallowed = self::swallowed_key_at( $text, $pos, $end );
			if ( null === $swallowed ) {
				$quoted = null !== $only && in_array( $only['kind'], array( 'escaped', 'quoted' ), true ) && '' !== $only['opener'];
				if ( $quoted ) {
					$out .= $only['opener'] . self::MASK . ( $only['closed'] ? $only['opener'] : '' );
				} else {
					$out .= self::MASK;
				}

				// The value is followed by a key separator, a line break and a quoted value: that value is masked too, and
				// so on along a chain of such lines. The separator and the line break are kept as they are. This loop, not
				// recursion, walks the chain, so its length does not grow the stack.
				$next = self::chained_value_at( $text, $end );
				if ( null === $next ) {
					return $end;
				}

				$out .= substr( $text, $end, $next - $end );
				$pos  = $next;
				continue;
			}

			// The value ends before the separator. The separator and the spaces after it are kept as they are, and the
			// value after them is masked the same way, so the loop goes on from there.
			[ $cut, $next ] = $swallowed;
			$out           .= ( $cut === $end && null !== $only && 'quoted' === $only['kind'] && '' !== $only['opener'] )
				? $only['opener'] . self::MASK . ( $only['closed'] ? $only['opener'] : '' )
				: self::MASK;
			$out           .= substr( $text, $cut, $next - $cut );
			$pos            = $next;
		}
	}

	/**
	 * Masks a quoted value on the line after a key that has no value on its own line (password:, then a line break,
	 * then "hunter22"). The line break and the spaces around it are copied as they are, and the value is masked by
	 * mask_value(), as a value on the key's line is. Only a double or single quoted value, or an escaped quote, is
	 * masked. A bare word or a bracket on the next line is not a value, so a log line after "Password:" keeps its
	 * first word. A blank line between the key and the value is not a line break here, so nothing is masked.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Offset just after the key's separator, where there is no value on the same line.
	 * @param string $out  Output so far; the line break and the masked value are appended to it.
	 * @return int Offset where the walk goes on. The offset is $pos when nothing is masked.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function next_line_value( string $text, int $pos, string &$out ): int {
		if ( 1 !== self::match_at( self::NEXT_LINE, $text, $gap, $pos ) ) {
			return $pos;
		}

		$start = $pos + strlen( $gap[0][0] );
		$item  = self::value_item( $text, $start );
		if ( null === $item || ! in_array( $item['kind'], array( 'escaped', 'quoted' ), true ) ) {
			return $pos;
		}
		if ( 1 !== self::match_at( self::AFTER_QUOTED, $text, $after, $start + $item['length'] ) ) {
			return $pos;
		}

		$out .= $gap[0][0];

		// mask_value() on a quoted or escaped value always masks it, so it never comes back here: the recursion is one level.
		return self::mask_value( $text, $start, $out );
	}

	/**
	 * Finds the next value of a chain of key lines: a separator right after a masked value, a line break, then a quoted
	 * or escaped value ("password":\n"x":\n"hunter22"). A complete pair on the next line ("x": "bob") is not a chain,
	 * because its separator is not followed by a line break. The chained value must also pass AFTER_QUOTED, which is read here too.
	 *
	 * @param string $text Text.
	 * @param int    $end  Offset where the masked value ends.
	 * @return int|null Offset where the next value starts, or null when the value is not followed by a chain.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function chained_value_at( string $text, int $end ): ?int {
		if ( 1 !== self::match_at( self::SWALLOWED_SEPARATOR, $text, $sep, $end ) ) {
			return null;
		}

		$after = $end + strlen( $sep[0][0] );
		if ( 1 !== self::match_at( self::NEXT_LINE, $text, $gap, $after ) ) {
			return null;
		}

		$start = $after + strlen( $gap[0][0] );
		$item  = self::value_item( $text, $start );
		if ( null === $item || ! in_array( $item['kind'], array( 'escaped', 'quoted' ), true ) ) {
			return null;
		}
		if ( 1 !== self::match_at( self::AFTER_QUOTED, $text, $tail, $start + $item['length'] ) ) {
			return null;
		}

		return $start;
	}

	/**
	 * Decides whether the value that runs from $pos to $end has swallowed a key. It has when a key separator follows the
	 * value after optional spaces or tabs (abc;$token = x), or when the value itself ends in a separator (abc,token: x),
	 * and another value follows that separator. Only the separator and the spaces after it are looked at, so the check
	 * costs no more than the value it follows.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Offset where the value starts.
	 * @param int    $end  Offset where the value ends.
	 * @return array{0: int, 1: int}|null The offset where the masked value ends, and the offset where the next value
	 *                                    starts; null when the value did not swallow a key.
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function swallowed_key_at( string $text, int $pos, int $end ): ?array {
		$tail = 0;
		if ( $end - 2 >= $pos && '=>' === substr( $text, $end - 2, 2 ) ) {
			$tail = 2;
		} elseif ( $end - 1 > $pos && ( ':' === $text[ $end - 1 ] || '=' === $text[ $end - 1 ] ) ) {
			$tail = 1;
		}

		if ( 0 !== $tail && 1 === self::match_at( self::SWALLOWED_SEPARATOR, $text, $s, $end - $tail ) ) {
			$next = $end - $tail + strlen( $s[0][0] );
			if ( null !== self::value_item( $text, $next ) ) {
				return array( $end - $tail, $next );
			}
		}

		if ( 1 === self::match_at( self::SWALLOWED_SEPARATOR, $text, $s, $end ) ) {
			$next = $end + strlen( $s[0][0] );
			if ( null !== self::value_item( $text, $next ) ) {
				return array( $end, $next );
			}
		}

		return null;
	}

	/**
	 * Walks the parts of a value from an offset, and returns the offset where the value ends. When the value is exactly one
	 * part, that part is returned in $only (null otherwise).
	 *
	 * @param string     $text  Text.
	 * @param int        $start Offset where the value starts.
	 * @param array|null $only  Set to the part when the value is one part.
	 * @return int Offset where the value ends.
	 */
	private static function value_span( string $text, int $start, ?array &$only ): int {
		$pos   = $start;
		$count = 0;
		$only  = null;

		for ( ;; ) {
			$item = self::value_item( $text, $pos );
			if ( null === $item ) {
				break;
			}

			$pos += $item['length'];
			++$count;
			$only = $item;

			// A value that opens with a quoted string or a bracket is that group alone, as it always was: the pair
			// after its closer (for example ,"n":1 in JSON) is a separate pair.
			if ( 1 === $count && in_array( $item['kind'], array( 'escaped', 'quoted', 'bracket' ), true ) ) {
				break;
			}
		}

		if ( 1 !== $count ) {
			$only = null;
		}

		return $pos;
	}

	/**
	 * The value part at an offset, or null when none starts there.
	 *
	 * @param string $text   Text.
	 * @param int    $offset Offset.
	 * @return array{length: int, kind: string, opener: string, closed: bool}|null
	 * @throws \RuntimeException If a regular expression fails.
	 */
	private static function value_item( string $text, int $offset ): ?array {
		$opener = self::escaped_opener_at( $text, $offset );
		if ( '' !== $opener ) {
			self::match_at( self::escaped_value_pattern( $opener ), $text, $e, $offset );

			return array(
				'length' => strlen( $e[0][0] ),
				'kind'   => 'escaped',
				'opener' => $opener,
				'closed' => isset( $e[1] ) && '' !== $e[1][0],
			);
		}

		$parts = array(
			'bracket'     => self::VALUE_BRACKET,
			'quoted'      => self::VALUE_QUOTED,
			'backslashes' => self::VALUE_BACKSLASHES,
			'bare'        => self::VALUE_BARE,
		);
		foreach ( $parts as $kind => $pattern ) {
			if ( 1 !== self::match_at( $pattern, $text, $m, $offset ) ) {
				continue;
			}

			$value = $m[0][0];
			$quote = ( '"' === $value[0] || "'" === $value[0] ) ? $value[0] : '';

			return array(
				'length' => strlen( $value ),
				'kind'   => $kind,
				'opener' => $quote,
				'closed' => '' !== $quote && strlen( $value ) >= 2 && str_ends_with( $value, $quote ),
			);
		}

		return null;
	}

	/**
	 * Callback for a Basic, Bearer or Negotiate token of 8 or more letters with an upper-case letter. A token from the plain
	 * word list is kept. A sensitive key name followed by a key separator (Bearer accessToken: x) is kept for the key rule.
	 * Any other token is masked, and the text after it is not touched.
	 *
	 * @param array<int, string> $m Match groups: 1 token, 2 the key-shaped suffix when there is one.
	 * @return string Replacement for the scheme word and the token.
	 */
	private static function scheme_token( array $m ): string {
		if ( in_array( strtolower( $m[1] ), self::SCHEME_PLAIN_WORDS, true ) ) {
			return $m[0];
		}

		$key_shaped = isset( $m[2] ) && '' !== $m[2];
		if ( $key_shaped && self::is_sensitive_key( $m[1] ) ) {
			return $m[0];
		}

		return self::MASK;
	}

	/**
	 * The backslash-escaped quote that opens a value at an offset, such as \" or \\\", or '' when there is none.
	 *
	 * @param string $text   Text to search.
	 * @param int    $offset Byte offset where the value would start.
	 * @return string The opener, or ''.
	 * @throws \RuntimeException If the regular expression fails.
	 */
	private static function escaped_opener_at( string $text, int $offset ): string {
		return 1 === self::match_at( self::ESCAPED_OPENER, $text, $o, $offset ) ? $o[0][0] : '';
	}

	/**
	 * The pattern for a value that opens with an escaped quote. Its closer is the same backslashes and quote, and only
	 * when no other backslash comes before them, so a deeper escaped quote is content. With no closer it runs to
	 * the end of the line. Each character is tested once, so it is linear. Group 1 is the closer, or empty.
	 *
	 * @param string $opener The escaped opening quote, which is also the closing quote.
	 * @return string A PCRE pattern anchored at the offset.
	 */
	private static function escaped_value_pattern( string $opener ): string {
		$backslashes = strlen( $opener ) - 1;
		$quote       = preg_quote( substr( $opener, -1 ), '~' );
		$opening     = str_repeat( '\\\\', $backslashes ) . $quote;
		$closer      = '(?<!\\\\)' . $opening;

		return '~\G' . $opening . '(?:(?!' . $closer . ')[^\r\n])*+(' . $closer . '|(?=[\r\n]|\z))~';
	}

	/**
	 * Callback for a database account in a connection error: "for user 'name'@'host'", with each part quoted in single
	 * quotes, double quotes or backticks, or unquoted. Each part is masked and keeps its quotes.
	 *
	 * @param array<int, string> $m Match groups: 1 prefix, 2 user, 3 host.
	 * @return string Replacement for the match.
	 */
	private static function database_account( array $m ): string {
		return $m[1] . self::mask_quoted( $m[2] ) . '@' . self::mask_quoted( $m[3] );
	}

	/**
	 * Masks a token that may be wrapped in one matching quote, keeping the quote.
	 *
	 * @param string $token A quoted or unquoted token.
	 * @return string The token with its content replaced by MASK.
	 */
	private static function mask_quoted( string $token ): string {
		$quote = $token[0] ?? '';
		if ( strlen( $token ) >= 2 && in_array( $quote, array( "'", '"', '`' ), true ) && str_ends_with( $token, $quote ) ) {
			return $quote . self::MASK . $quote;
		}

		return self::MASK;
	}

	/**
	 * Callback for define( 'NAME', 'value' ). Masks the value when the constant's name is sensitive, and keeps its
	 * quotes. A value with the other quote character, or with escaped quotes, is masked whole.
	 *
	 * @param array<int, string> $m Match groups: 1 prefix, 2 quote, 3 name, 4 separator, 5 value with quotes.
	 * @return string Replacement for the match.
	 */
	private static function define_pair( array $m ): string {
		if ( ! self::is_sensitive_key( $m[3] ) ) {
			return $m[0];
		}

		$quote = $m[5][0];

		return $m[1] . $m[2] . $m[3] . $m[2] . $m[4] . $quote . self::MASK . $quote;
	}

	/**
	 * Callback for a serialized pair. The value of a sensitive key is masked. The s:N length label is left as it was.
	 *
	 * @param array<int, string> $m Match groups: 1 key and value opening, 2 key, 3 value, 4 closing.
	 * @return string Replacement for the match.
	 */
	private static function serialized_pair( array $m ): string {
		if ( ! self::is_sensitive_key( $m[2] ) ) {
			return $m[0];
		}

		return $m[1] . self::MASK . $m[4];
	}

	/**
	 * Callback for a run of digits that may be a card number. Masks it when it is 13 to 19 digits and passes Luhn. A
	 * 13-digit run with no separators that starts with 1 is a millisecond time stamp, and is kept.
	 *
	 * @param array<int, string> $m Match groups.
	 * @return string Replacement.
	 * @throws \RuntimeException If the digits cannot be extracted.
	 */
	private static function card( array $m ): string {
		$digits = preg_replace( '/\D/', '', $m[0] );
		if ( ! is_string( $digits ) ) {
			throw new \RuntimeException( 'Card pattern failed.' );
		}

		$length = strlen( $digits );
		if ( $length < 13 || $length > 19 || ! self::luhn( $digits ) ) {
			return $m[0];
		}

		if ( 13 === $length && $digits === $m[0] && '1' === $digits[0] ) {
			return $m[0];
		}

		return self::CARD_MASK;
	}

	/**
	 * Whether a string of digits passes the Luhn check.
	 *
	 * @param string $digits Digits only.
	 * @return bool
	 */
	private static function luhn( string $digits ): bool {
		$sum    = 0;
		$double = false;

		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$digit = (int) $digits[ $i ];
			if ( $double ) {
				$digit *= 2;
				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}
			$sum   += $digit;
			$double = ! $double;
		}

		return 0 === $sum % 10;
	}

	/**
	 * Callback for a long run of opaque characters. Masks it only if it has both a letter and a digit, and keeps a UUID.
	 *
	 * @param array<int, string> $m Match groups.
	 * @return string Replacement for the match.
	 */
	private static function opaque_run( array $m ): string {
		$run = $m[0];
		if ( 1 === preg_match( self::UUID, $run ) ) {
			return $run;
		}

		return ( 1 === preg_match( '/[A-Za-z]/', $run ) && 1 === preg_match( '/[0-9]/', $run ) ) ? self::MASK : $run;
	}

	/**
	 * Finds the next match of a pattern at or after an offset, with offsets.
	 *
	 * @param string $pattern PCRE pattern.
	 * @param string $subject Text.
	 * @param array  $matches Set to the match, with offsets.
	 * @param int    $offset  Byte offset to start at.
	 * @return int 1 on a match, 0 on none.
	 * @throws \RuntimeException If the regular expression fails.
	 */
	private static function match_at( string $pattern, string $subject, ?array &$matches, int $offset ): int {
		$result = preg_match( $pattern, $subject, $matches, PREG_OFFSET_CAPTURE, $offset );
		if ( false === $result ) {
			throw new \RuntimeException( 'Redaction pattern failed.' );
		}

		return $result;
	}

	/**
	 * Replaces every match of a pattern with a fixed string.
	 *
	 * @param string $pattern     PCRE pattern.
	 * @param string $replacement Replacement.
	 * @param string $subject     Text.
	 * @return string Result.
	 * @throws \RuntimeException If the regular expression fails.
	 */
	private static function replace( string $pattern, string $replacement, string $subject ): string {
		$result = preg_replace( $pattern, $replacement, $subject );
		if ( ! is_string( $result ) ) {
			throw new \RuntimeException( 'Redaction pattern failed.' );
		}

		return $result;
	}

	/**
	 * Replaces every match of a pattern with the result of a callback.
	 *
	 * @param string   $pattern  PCRE pattern.
	 * @param callable $callback Receives the match groups and returns the replacement.
	 * @param string   $subject  Text.
	 * @return string Result.
	 * @throws \RuntimeException If the regular expression fails.
	 */
	private static function replace_callback( string $pattern, callable $callback, string $subject ): string {
		$result = preg_replace_callback( $pattern, $callback, $subject );
		if ( ! is_string( $result ) ) {
			throw new \RuntimeException( 'Redaction pattern failed.' );
		}

		return $result;
	}

	/**
	 * Removes every byte sequence that is not valid UTF-8. Valid multi-byte characters are kept.
	 *
	 * Written without mbstring, and without the /u modifier, so that it runs on any bytes.
	 *
	 * @param string $text Text of any encoding.
	 * @return string Valid UTF-8 text.
	 * @throws \RuntimeException If the regular expression fails.
	 */
	private static function valid_utf8( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}

		$result = preg_replace_callback(
			'/((?:[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}))|[\x80-\xFF]/',
			static fn( array $m ): string => $m[1] ?? '',
			$text
		);
		if ( ! is_string( $result ) ) {
			throw new \RuntimeException( 'UTF-8 repair failed.' );
		}

		return $result;
	}
}

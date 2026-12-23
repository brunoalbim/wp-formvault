<?php
/**
 * SMTP delivery for every e-mail sent through wp_mail().
 *
 * @package WPFormVault
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPFV_SMTP {
	/** Constant that, when defined in wp-config.php, replaces the saved password. */
	const PASSWORD_CONSTANT = 'WPFV_SMTP_PASSWORD';

	/** Prefix of the encrypted password stored in the options table. */
	const CIPHER_PREFIX = 'wpfv1:';

	/** Length of the secretbox nonce (SODIUM_CRYPTO_SECRETBOX_NONCEBYTES). */
	const NONCE_BYTES = 24;

	/** Lines kept from the SMTP conversation. */
	const TRANSCRIPT_LINES = 60;

	/** @var array|null Settings used instead of the saved ones while a test e-mail is sent. */
	private static $override = null;

	/** @var array|null Saved settings resolved once per request. */
	private static $cache = null;

	/** @var string[] SMTP conversation of the current message, without client commands. */
	private static $transcript = array();

	/** @var array Details of the last failure reported by wp_mail(). */
	private static $last_failure = array();

	/** @var int Depth of FormVault's own notifications, which log their failures themselves. */
	private static $own_delivery = 0;

	/** @var bool Whether the current message was configured for SMTP. */
	private static $configured = false;

	/** Register the hooks. */
	public static function boot() {
		add_filter( 'wp_mail', array( __CLASS__, 'start_message' ), 1 );
		add_filter( 'wp_mail_from', array( __CLASS__, 'filter_from' ), 999 );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'filter_from_name' ), 999 );
		add_action( 'phpmailer_init', array( __CLASS__, 'configure' ), 999 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'record_failure' ) );
		add_action( 'wp_ajax_wpfv_test_smtp', array( __CLASS__, 'ajax_test' ) );
		add_action( 'add_option_' . WPFV_Settings::GLOBAL_OPTION, array( __CLASS__, 'flush_cache' ) );
		add_action( 'update_option_' . WPFV_Settings::GLOBAL_OPTION, array( __CLASS__, 'flush_cache' ) );
	}

	/** Forget the settings resolved in this request (the option changed). */
	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Saved option defaults, merged into WPFV_Settings::global_defaults().
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'smtp_enabled'    => false,
			'smtp_provider'   => 'other',
			'smtp_host'       => '',
			'smtp_port'       => 587,
			'smtp_encryption' => 'tls',
			'smtp_auth'       => true,
			'smtp_username'   => '',
			'smtp_password'   => '',
			'smtp_from_email' => '',
			'smtp_from_name'  => '',
		);
	}

	/**
	 * Provider presets. They only fill server, port and encryption on the screen.
	 *
	 * @return array
	 */
	public static function presets() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? preg_replace( '/^www\./', '', strtolower( $host ) ) : '';

		return array(
			'hostinger'    => array(
				'label'      => 'Hostinger',
				'host'       => 'smtp.hostinger.com',
				'port'       => 465,
				'encryption' => 'ssl',
				'hint'       => 'Use o e-mail completo e a senha da caixa criada no hPanel.',
			),
			'cpanel'       => array(
				'label'      => 'Hospedagem com cPanel',
				'host'       => $host ? 'mail.' . $host : '',
				'port'       => 465,
				'encryption' => 'ssl',
				'hint'       => 'Confira o servidor em cPanel › Contas de e-mail › Connect Devices. Se o certificado não for do seu domínio, use o nome do servidor indicado ali.',
			),
			'google'       => array(
				'label'      => 'Gmail / Google Workspace',
				'host'       => 'smtp.gmail.com',
				'port'       => 587,
				'encryption' => 'tls',
				'hint'       => 'Exige uma senha de app (a conta precisa ter verificação em duas etapas). A senha normal da conta é recusada.',
			),
			'microsoft365' => array(
				'label'      => 'Microsoft 365 / Outlook',
				'host'       => 'smtp.office365.com',
				'port'       => 587,
				'encryption' => 'tls',
				'hint'       => 'O administrador precisa habilitar o SMTP AUTH na organização e na caixa. A Microsoft está desligando a autenticação por senha; quando ela for removida, será preciso outro método de envio.',
			),
			'other'        => array(
				'label'      => 'Outro',
				'host'       => '',
				'port'       => 587,
				'encryption' => 'tls',
				'hint'       => 'Use o servidor, a porta e a criptografia informados pelo provedor do e-mail.',
			),
		);
	}

	/**
	 * Effective settings: the test override or the saved option.
	 *
	 * @return array
	 */
	public static function settings() {
		if ( null !== self::$override ) {
			return self::$override;
		}
		if ( null === self::$cache ) {
			self::$cache = self::from_global( WPFV_Settings::get_global() );
		}
		return self::$cache;
	}

	/**
	 * Convert the stored option into runtime settings (with the plain password).
	 *
	 * @param array $global Saved global settings.
	 * @return array
	 */
	public static function from_global( $global ) {
		$global     = array_merge( self::defaults(), is_array( $global ) ? $global : array() );
		$encryption = in_array( $global['smtp_encryption'], array( 'ssl', 'tls', 'none' ), true ) ? $global['smtp_encryption'] : 'tls';

		return array(
			'enabled'    => ! empty( $global['smtp_enabled'] ),
			'host'       => (string) $global['smtp_host'],
			'port'       => (int) $global['smtp_port'],
			'encryption' => $encryption,
			'auth'       => ! empty( $global['smtp_auth'] ),
			'username'   => (string) $global['smtp_username'],
			'password'   => self::password( $global ),
			'from_email' => (string) $global['smtp_from_email'],
			'from_name'  => (string) $global['smtp_from_name'],
		);
	}

	/**
	 * Whether the settings are complete enough to send through SMTP.
	 *
	 * @param array $settings Runtime settings.
	 * @return bool
	 */
	public static function is_ready( $settings ) {
		if ( empty( $settings['enabled'] ) || '' === $settings['host'] || $settings['port'] < 1 ) {
			return false;
		}
		return empty( $settings['auth'] ) || ( '' !== $settings['username'] && '' !== $settings['password'] );
	}

	/**
	 * Start of every wp_mail(): forget the previous message's diagnostics.
	 *
	 * @param array $atts wp_mail() arguments.
	 * @return array Unchanged arguments.
	 */
	public static function start_message( $atts ) {
		self::$transcript = array();
		self::$configured = false;
		return $atts;
	}

	/**
	 * Force the SMTP sender. wp_mail() validates the sender before phpmailer_init,
	 * so an invalid default (wordpress@localhost) must be replaced here.
	 *
	 * @param string $from Sender chosen by WordPress or another plugin.
	 * @return string
	 */
	public static function filter_from( $from ) {
		$settings = self::settings();
		if ( ! self::is_ready( $settings ) ) {
			return $from;
		}
		$forced = self::from_email( $settings );
		return '' !== $forced ? $forced : $from;
	}

	/**
	 * Replace WordPress' default sender name; names set by other plugins are kept.
	 *
	 * @param string $name Sender name.
	 * @return string
	 */
	public static function filter_from_name( $name ) {
		$settings = self::settings();
		if ( ! self::is_ready( $settings ) || ( '' !== (string) $name && 'WordPress' !== $name ) ) {
			return $name;
		}
		return self::from_name( $settings );
	}

	/**
	 * Point PHPMailer at the configured server.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer used by wp_mail().
	 * @return void
	 */
	public static function configure( $phpmailer ) {
		self::$transcript = array();
		$settings         = self::settings();
		if ( ! self::is_ready( $settings ) ) {
			return;
		}

		self::$configured = true;
		$phpmailer->isSMTP();
		$phpmailer->Host        = $settings['host'];
		$phpmailer->Port        = $settings['port'];
		$phpmailer->SMTPSecure  = 'none' === $settings['encryption'] ? '' : $settings['encryption'];
		$phpmailer->SMTPAutoTLS = 'none' !== $settings['encryption'];
		$phpmailer->SMTPAuth    = ! empty( $settings['auth'] );
		$phpmailer->Username    = $phpmailer->SMTPAuth ? $settings['username'] : '';
		$phpmailer->Password    = $phpmailer->SMTPAuth ? $settings['password'] : '';
		$phpmailer->Timeout     = max( 5, (int) apply_filters( 'wpfv_smtp_timeout', 20 ) );

		// Keep the server replies for diagnostics. Client commands carry credentials and are dropped.
		$phpmailer->SMTPDebug   = 3;
		$phpmailer->Debugoutput = array( __CLASS__, 'collect_debug' );

		$from = self::from_email( $settings );
		if ( '' !== $from ) {
			$name = (string) $phpmailer->FromName;
			if ( '' === $name || 'WordPress' === $name ) {
				$name = self::from_name( $settings );
			}
			try {
				$phpmailer->setFrom( $from, $name, false );
				$phpmailer->Sender = $from;
			} catch ( Exception $e ) {
				$phpmailer->Sender = ''; // wp_mail() keeps the sender it already set.
			}
		}

		/**
		 * Fires after WP FormVault configures PHPMailer for SMTP.
		 *
		 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer used by wp_mail().
		 */
		do_action( 'wpfv_smtp_configured', $phpmailer );
	}

	/**
	 * PHPMailer debug callback: keep server replies and connection errors only.
	 *
	 * @param string $line  Debug line.
	 * @param int    $level Debug level.
	 * @return void
	 */
	public static function collect_debug( $line, $level = 0 ) {
		unset( $level );
		$line = self::redact_line( $line );
		if ( '' === $line ) {
			return;
		}
		self::$transcript[] = $line;
		if ( count( self::$transcript ) > self::TRANSCRIPT_LINES ) {
			array_shift( self::$transcript );
		}
	}

	/**
	 * Drop client commands (credentials and message content) and trim the rest.
	 *
	 * @param string $line Raw debug line.
	 * @return string Empty when the line must not be kept.
	 */
	public static function redact_line( $line ) {
		$line = trim( preg_replace( '/\s+/', ' ', (string) $line ) );
		if ( '' === $line || 0 === stripos( $line, 'CLIENT -> SERVER' ) ) {
			return '';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $line, 0, 300 ) : substr( $line, 0, 300 );
	}

	/**
	 * Keep the details of a failed wp_mail() and log failures of other senders.
	 *
	 * @param WP_Error $error Error passed by wp_mail().
	 * @return void
	 */
	public static function record_failure( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return;
		}
		$settings  = self::settings();
		$smtp      = self::$configured;
		$message   = trim( $error->get_error_message() );
		$data      = $error->get_error_data();
		$data      = is_array( $data ) ? $data : array();
		$conflicts = $smtp ? array() : self::conflicts();
		$hint      = self::failure_hint(
			$message . "\n" . implode( "\n", self::$transcript ),
			$settings,
			$smtp,
			$conflicts,
			! $smtp && ! empty( $settings['enabled'] ) && 'unreadable' === self::password_status( WPFV_Settings::get_global() )
		);

		if ( $smtp ) {
			$mailer = 'smtp';
			$server = self::server_label( $settings );
		} elseif ( $conflicts ) {
			$mailer = 'plugin';
			$server = implode( ', ', $conflicts );
		} else {
			$mailer = 'mail';
			$server = '';
		}

		self::$last_failure = array(
			'message'    => $message,
			'mailer'     => $mailer,
			'server'     => $server,
			'hint'       => $hint,
			'transcript' => $smtp ? self::$transcript : array(),
		);

		if ( self::$own_delivery > 0 || null !== self::$override ) {
			return;
		}

		$subject = isset( $data['subject'] ) ? sanitize_text_field( (string) $data['subject'] ) : '';
		$to      = isset( $data['to'] ) ? (array) $data['to'] : array();
		( new WPFV_Submission_Repository() )->log(
			'error',
			'email',
			'Falha no envio de e-mail do site' . ( '' !== $subject ? ' — ' . $subject : '' ) . '.',
			array(
				'mailer'     => self::$last_failure['mailer'],
				'server'     => self::$last_failure['server'],
				'recipients' => count( $to ),
				'error'      => $message,
				'hint'       => self::$last_failure['hint'],
				'transcript' => self::$last_failure['transcript'],
			)
		);
	}

	/**
	 * Hint for a failed wp_mail(), according to who actually sent the message.
	 *
	 * @param string   $text       Error message and SMTP conversation.
	 * @param array    $settings   Runtime SMTP settings.
	 * @param bool     $configured Whether this plugin configured the message for SMTP.
	 * @param string[] $conflicts  Other plugins or code that control e-mail delivery.
	 * @param bool     $unreadable Whether the saved password could not be decrypted.
	 * @return string
	 */
	public static function failure_hint( $text, $settings, $configured, $conflicts, $unreadable = false ) {
		if ( $configured ) {
			return self::hint( $text, $settings );
		}
		if ( $conflicts ) {
			return sprintf( 'O envio é feito por %s, e não pelo SMTP do WP FormVault. Veja a causa no registro desse plugin.', implode( ', ', $conflicts ) );
		}
		if ( ! empty( $settings['enabled'] ) ) {
			return self::incomplete_message( $unreadable ) . ' Este e-mail saiu pelo envio padrão da hospedagem.';
		}
		return self::hint( $text, null );
	}

	/**
	 * Explain why an enabled SMTP is not being used.
	 *
	 * @param bool $unreadable Whether the saved password could not be decrypted.
	 * @return string
	 */
	public static function incomplete_message( $unreadable ) {
		return $unreadable
			? 'O envio por SMTP está ativado, mas a senha salva não pôde ser lida (as chaves do wp-config.php mudaram): digite a senha de novo em Contatos › Configurações › E-mail.'
			: 'O envio por SMTP está ativado, mas incompleto: informe servidor, porta, usuário e senha em Contatos › Configurações › E-mail.';
	}

	/** Mark the start of a FormVault notification (its failure is logged by the integration). */
	public static function begin_own_delivery() {
		self::$own_delivery++;
		self::$last_failure = array();
	}

	/**
	 * Mark the end of a FormVault notification.
	 *
	 * @return array Failure details, empty when wp_mail() did not report one.
	 */
	public static function end_own_delivery() {
		self::$own_delivery = max( 0, self::$own_delivery - 1 );
		return self::$last_failure;
	}

	/**
	 * Explain the most likely cause of a failure in plain Portuguese.
	 *
	 * @param string     $text     Error message and SMTP conversation.
	 * @param array|null $settings SMTP settings, or null when PHP mail() was used.
	 * @return string
	 */
	public static function hint( $text, $settings = null ) {
		$text = strtolower( (string) $text );

		if ( false !== strpos( $text, 'invalid address' ) ) {
			return 'Endereço de e-mail inválido no remetente ou no destinatário. Confira o e-mail do remetente em Contatos › Configurações › E-mail e o endereço de quem deve receber.';
		}
		if ( null === $settings ) {
			return 'O envio padrão da hospedagem (função mail() do PHP) falhou ou está bloqueado. Configure o SMTP em Contatos › Configurações › E-mail.';
		}

		$server = self::server_label( $settings );
		$rules  = array(
			array( array( '5.7.139', 'smtpclientauthentication is disabled', 'basic authentication is disabled' ), 'O Microsoft 365 recusou a autenticação por senha: o SMTP AUTH está desativado na organização ou na caixa. O administrador do Microsoft 365 precisa habilitá-lo.' ),
			array( array( 'application-specific password', '5.7.9' ), 'O Google exige uma senha de app. Crie uma em Conta Google › Segurança › Senhas de app (requer verificação em duas etapas) e use-a no lugar da senha da conta.' ),
			array( array( 'sendasdenied', 'not owned by', 'sender address rejected', '5.7.60', 'not authorized to send', 'sender not allowed' ), 'O servidor recusou o remetente. Use como e-mail do remetente o mesmo endereço do usuário ou um alias autorizado nessa conta.' ),
			array( array( ' 535 ', ' 535-', '5.7.8', '5.7.3 ', 'authentication failed', 'authentication unsuccessful', 'username and password not accepted', 'invalid login', 'username command failed', 'password command failed', 'auth command failed' ), 'Usuário ou senha recusados pelo servidor. Confira o e-mail completo e a senha da caixa.' ),
			array( array( 'certificate verify failed', 'peer certificate', 'did not match expected cn', 'certificate' ), 'O certificado do servidor não confere com o nome informado. Use o nome de servidor indicado pelo provedor (em hospedagens com cPanel, costuma ser o nome do servidor, e não mail.seudominio).' ),
			array( array( 'wrong version number', 'unknown protocol', 'starttls command failed' ), 'A criptografia não combina com a porta. Use SSL com a porta 465 ou TLS com a porta 587.' ),
			array( array( 'getaddrinfo', 'name or service not known', 'php_network_getaddresses', 'no such host', 'temporary failure in name resolution' ), sprintf( 'O servidor %s não foi encontrado. Confira o nome digitado.', $settings['host'] ) ),
			array( array( 'connection refused', '(111)' ), sprintf( 'A conexão com %s foi recusada. Confira servidor e porta; se estiverem certos, a hospedagem pode bloquear essa porta.', $server ) ),
			array( array( 'timed out', '(110)' ), sprintf( 'O site não conseguiu se conectar a %s no tempo limite. A hospedagem pode bloquear conexões de saída nessa porta: tente a outra (465 com SSL ou 587 com TLS) ou peça a liberação à hospedagem.', $server ) ),
			array( array( 'recipients failed', 'recipient address rejected', '5.1.1', 'user unknown' ), 'O servidor recusou o destinatário. Confira o endereço de quem deve receber o e-mail.' ),
		);

		foreach ( $rules as $rule ) {
			foreach ( $rule[0] as $needle ) {
				if ( false !== strpos( $text, $needle ) ) {
					return $rule[1];
				}
			}
		}

		return sprintf( 'Não foi possível enviar por %s. Confira servidor, porta e criptografia (465 usa SSL; 587 usa TLS) e veja a conversa com o servidor abaixo.', $server );
	}

	/**
	 * Server, port and encryption for messages.
	 *
	 * @param array $settings Runtime settings.
	 * @return string
	 */
	public static function server_label( $settings ) {
		$labels = array( 'ssl' => 'SSL', 'tls' => 'TLS', 'none' => 'sem criptografia' );
		return sprintf( '%s:%d (%s)', $settings['host'], (int) $settings['port'], $labels[ $settings['encryption'] ] );
	}

	/**
	 * Sender address: the configured one, or the SMTP username when it is an e-mail.
	 *
	 * @param array $settings Runtime settings.
	 * @return string
	 */
	public static function from_email( $settings ) {
		if ( is_email( $settings['from_email'] ) ) {
			return $settings['from_email'];
		}
		return is_email( $settings['username'] ) ? $settings['username'] : '';
	}

	/**
	 * Sender name used when the message keeps WordPress' default name.
	 *
	 * @param array $settings Runtime settings.
	 * @return string
	 */
	public static function from_name( $settings ) {
		return '' !== $settings['from_name'] ? $settings['from_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Sanitize the SMTP fields of the settings form into stored option values.
	 *
	 * @param array $input   Unslashed request data.
	 * @param array $current Current global settings.
	 * @return array smtp_* keys.
	 */
	public static function sanitize_for_save( $input, $current ) {
		$current    = array_merge( self::defaults(), is_array( $current ) ? $current : array() );
		$provider   = isset( $input['smtp_provider'] ) ? sanitize_key( $input['smtp_provider'] ) : 'other';
		$encryption = isset( $input['smtp_encryption'] ) ? sanitize_key( $input['smtp_encryption'] ) : 'tls';
		$encryption = in_array( $encryption, array( 'ssl', 'tls', 'none' ), true ) ? $encryption : 'tls';
		$port       = isset( $input['smtp_port'] ) ? absint( $input['smtp_port'] ) : 0;
		if ( $port < 1 || $port > 65535 ) {
			$port = 'ssl' === $encryption ? 465 : 587;
		}
		$host     = isset( $input['smtp_host'] ) ? strtolower( trim( (string) $input['smtp_host'] ) ) : '';
		$host     = preg_replace( '#^[a-z]+://#', '', $host );
		$host     = preg_replace( '#[:/].*$#', '', $host );
		$host     = preg_replace( '/[^a-z0-9.\-]/', '', $host );
		$password = isset( $input['smtp_password'] ) ? str_replace( array( "\r", "\n", "\0" ), '', (string) $input['smtp_password'] ) : '';
		$from     = isset( $input['smtp_from_email'] ) ? sanitize_email( (string) $input['smtp_from_email'] ) : '';

		return array(
			'smtp_enabled'    => ! empty( $input['smtp_enabled'] ),
			'smtp_provider'   => array_key_exists( $provider, self::presets() ) ? $provider : 'other',
			'smtp_host'       => $host,
			'smtp_port'       => $port,
			'smtp_encryption' => $encryption,
			'smtp_auth'       => ! empty( $input['smtp_auth'] ),
			'smtp_username'   => isset( $input['smtp_username'] ) ? sanitize_text_field( (string) $input['smtp_username'] ) : '',
			'smtp_password'   => '' !== $password ? self::encrypt( $password ) : (string) $current['smtp_password'],
			'smtp_from_email' => is_email( $from ) ? $from : '',
			'smtp_from_name'  => isset( $input['smtp_from_name'] ) ? sanitize_text_field( (string) $input['smtp_from_name'] ) : '',
		);
	}

	/**
	 * Where the password comes from: constant, saved, unreadable or empty.
	 *
	 * @param array $global Saved global settings.
	 * @return string
	 */
	public static function password_status( $global ) {
		if ( self::password_from_constant() ) {
			return 'constant';
		}
		$stored = isset( $global['smtp_password'] ) ? (string) $global['smtp_password'] : '';
		if ( '' === $stored ) {
			return 'empty';
		}
		return '' !== self::decrypt( $stored ) ? 'saved' : 'unreadable';
	}

	/** Whether wp-config.php defines the password. */
	public static function password_from_constant() {
		return defined( self::PASSWORD_CONSTANT ) && '' !== (string) constant( self::PASSWORD_CONSTANT );
	}

	/**
	 * Plain password: the wp-config.php constant or the decrypted option.
	 *
	 * @param array $global Saved global settings.
	 * @return string
	 */
	private static function password( $global ) {
		if ( self::password_from_constant() ) {
			return (string) constant( self::PASSWORD_CONSTANT );
		}
		return self::decrypt( isset( $global['smtp_password'] ) ? (string) $global['smtp_password'] : '' );
	}

	/**
	 * Encrypt a secret with a key derived from the site salts.
	 *
	 * @param string $plain Secret.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( self::NONCE_BYTES );
		return self::CIPHER_PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/**
	 * Decrypt a value produced by encrypt(). Returns '' when the salts changed.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		if ( '' === $stored || 0 !== strpos( $stored, self::CIPHER_PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::CIPHER_PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= self::NONCE_BYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, self::NONCE_BYTES ), substr( $raw, 0, self::NONCE_BYTES ), self::key() );
		} catch ( Exception $e ) {
			return '';
		}
		return false === $plain ? '' : $plain;
	}

	/** 32-byte key derived from AUTH_KEY and AUTH_SALT. */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|wpfv-smtp', true );
	}

	/**
	 * Other plugins that also change how WordPress sends e-mail.
	 *
	 * @return string[]
	 */
	public static function conflicts() {
		$known  = array(
			'wp-mail-smtp'     => 'WP Mail SMTP',
			'wp-mail-smtp-pro' => 'WP Mail SMTP Pro',
			'fluent-smtp'      => 'FluentSMTP',
			'post-smtp'        => 'Post SMTP',
			'easy-wp-smtp'     => 'Easy WP SMTP',
			'smtp-mailer'      => 'SMTP Mailer',
			'wp-smtp'          => 'WP SMTP',
			'gosmtp'           => 'GoSMTP',
		);
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$found = array();
		foreach ( $active as $basename ) {
			$slug = strtok( (string) $basename, '/' );
			if ( isset( $known[ $slug ] ) ) {
				$found[ $slug ] = $known[ $slug ];
			}
		}

		if ( function_exists( 'wp_mail' ) ) {
			$reflection = new ReflectionFunction( 'wp_mail' );
			$file       = wp_normalize_path( (string) $reflection->getFileName() );
			if ( '' !== $file && false === strpos( $file, '/wp-includes/pluggable.php' ) ) {
				$plugins = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
				$owner = 0 === strpos( $file, $plugins ) ? strtok( substr( $file, strlen( $plugins ) ), '/' ) : basename( dirname( $file ) );
				if ( ! isset( $found[ $owner ] ) ) {
					$found[ $owner ] = sprintf( 'código em %s que substitui a função wp_mail()', $owner );
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	/** AJAX: send a test e-mail with the settings on the screen, without saving them. */
	public static function ajax_test() {
		check_ajax_referer( 'wpfv_admin' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Acesso negado.', 'wp-formvault' ) ), 403 );
		}

		$global   = WPFV_Settings::get_global();
		$input    = wp_unslash( $_POST );
		$stored   = array_merge( $global, self::sanitize_for_save( is_array( $input ) ? $input : array(), $global ) );
		$settings = self::from_global( $stored );
		$to       = isset( $input['smtp_test_to'] ) ? sanitize_email( (string) $input['smtp_test_to'] ) : '';
		$settings['enabled'] = true;

		$problem = '';
		if ( ! is_email( $to ) ) {
			$problem = 'Informe um e-mail válido para receber o teste.';
		} elseif ( '' === $settings['host'] ) {
			$problem = 'Informe o servidor SMTP.';
		} elseif ( $settings['auth'] && '' === $settings['username'] ) {
			$problem = 'Informe o usuário.';
		} elseif ( $settings['auth'] && '' === $settings['password'] ) {
			$problem = 'unreadable' === self::password_status( $global ) && empty( $input['smtp_password'] )
				? 'A senha salva não pôde ser lida (as chaves do wp-config.php mudaram). Digite a senha de novo.'
				: 'Informe a senha.';
		}
		if ( '' !== $problem ) {
			wp_send_json_error( array( 'message' => $problem ) );
		}

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$from    = self::from_email( $settings );
		$subject = sprintf( '[%s] Teste de envio por SMTP', $site );
		$body    = '<p>Este é um e-mail de teste do WP FormVault.</p>'
			. '<p>Se você está lendo esta mensagem, o envio por SMTP de <strong>' . esc_html( $site ) . '</strong> está funcionando.</p>'
			. '<p><strong>Servidor:</strong> ' . esc_html( self::server_label( $settings ) ) . '<br>'
			. '<strong>Usuário:</strong> ' . esc_html( $settings['auth'] ? $settings['username'] : 'sem autenticação' ) . '<br>'
			. '<strong>Remetente:</strong> ' . esc_html( '' !== $from ? $from : 'padrão do WordPress' ) . '<br>'
			. '<strong>Enviado em:</strong> ' . esc_html( wp_date( 'd/m/Y H:i:s' ) ) . '</p>';

		self::$override     = $settings;
		self::$last_failure = array();
		self::$configured   = false;
		$sent               = wp_mail( $to, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		$used               = self::$configured;
		$transcript         = self::$transcript;
		$failure            = self::$last_failure;
		self::$override     = null;

		if ( ! $used ) {
			// Another plugin took over wp_mail(): the result says nothing about this screen.
			$conflicts = self::conflicts();
			$sent      = false;
			$data      = array(
				'message'    => 'O teste não passou pelo SMTP desta tela: ' . ( $conflicts ? sprintf( 'o envio de e-mails é controlado por %s.', implode( ', ', $conflicts ) ) : 'outro código assumiu o envio de e-mails.' ),
				'hint'       => 'Para usar o SMTP do WP FormVault, desative o outro plugin. Para usar o outro plugin, deixe o SMTP desta tela desligado e teste pelo próprio plugin.',
				'transcript' => '',
			);
		} else {
			$data = array(
				'message'    => $sent
					? sprintf( 'E-mail de teste enviado para %s. Confira a caixa de entrada e o spam.', $to )
					: 'Falha no envio: ' . ( ! empty( $failure['message'] ) ? $failure['message'] : 'wp_mail() não confirmou o envio.' ),
				'hint'       => $sent ? '' : ( ! empty( $failure['hint'] ) ? $failure['hint'] : self::hint( implode( "\n", $transcript ), $settings ) ),
				'transcript' => implode( "\n", $transcript ),
			);
		}

		( new WPFV_Submission_Repository() )->log(
			$sent ? 'success' : 'error',
			'email',
			$sent ? 'Teste de SMTP enviado.' : 'Falha no teste de SMTP.',
			array(
				'test'       => true,
				'server'     => self::server_label( $settings ),
				'username'   => $settings['auth'] ? $settings['username'] : '',
				'from'       => $from,
				'error'      => $sent ? '' : $data['message'],
				'hint'       => $data['hint'],
				'transcript' => $used ? $transcript : array(),
			)
		);

		$sent ? wp_send_json_success( $data ) : wp_send_json_error( $data );
	}
}

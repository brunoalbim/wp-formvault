<?php
/**
 * Pure PHP tests for WPFV_SMTP (run: php tests/smtp_test.php).
 *
 * @package WPFormVault
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['wpfv_test_salt'] = 'salt-a';

function wp_salt( $scheme ) { return $GLOBALS['wpfv_test_salt'] . $scheme; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_email( $value ) { return filter_var( trim( (string) $value ), FILTER_SANITIZE_EMAIL ); }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? $value : false; }
function home_url() { return 'https://www.cliente.com.br/'; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function get_bloginfo( $show ) { return 'Cliente &amp; Cia'; }
function wp_specialchars_decode( $value ) { return html_entity_decode( $value, ENT_QUOTES ); }

require dirname( __DIR__ ) . '/includes/class-smtp.php';

$failures = 0;
function check( $label, $condition ) {
	global $failures;
	if ( $condition ) {
		echo "ok   - $label\n";
		return;
	}
	$failures++;
	echo "FAIL - $label\n";
}

// Encryption.
$cipher = WPFV_SMTP::encrypt( 'S3nh@ <com> %20 espaço' );
check( 'cifra tem prefixo e não contém a senha', 0 === strpos( $cipher, WPFV_SMTP::CIPHER_PREFIX ) && false === strpos( $cipher, 'S3nh@' ) );
check( 'decifra a mesma senha', 'S3nh@ <com> %20 espaço' === WPFV_SMTP::decrypt( $cipher ) );
check( 'duas cifras da mesma senha são diferentes', WPFV_SMTP::encrypt( 'abc' ) !== WPFV_SMTP::encrypt( 'abc' ) );
check( 'valor vazio ou adulterado decifra como vazio', '' === WPFV_SMTP::decrypt( '' ) && '' === WPFV_SMTP::decrypt( 'abc' ) && '' === WPFV_SMTP::decrypt( WPFV_SMTP::CIPHER_PREFIX . 'xx' ) );
$GLOBALS['wpfv_test_salt'] = 'salt-b';
check( 'com outras chaves do wp-config a senha não é lida', '' === WPFV_SMTP::decrypt( $cipher ) );
check( 'senha ilegível é sinalizada', 'unreadable' === WPFV_SMTP::password_status( array( 'smtp_password' => $cipher ) ) );
$GLOBALS['wpfv_test_salt'] = 'salt-a';
check( 'senha salva é sinalizada', 'saved' === WPFV_SMTP::password_status( array( 'smtp_password' => $cipher ) ) );
check( 'sem senha é sinalizado', 'empty' === WPFV_SMTP::password_status( array( 'smtp_password' => '' ) ) );

// Sanitization.
$current = array( 'smtp_password' => $cipher );
$saved   = WPFV_SMTP::sanitize_for_save(
	array(
		'smtp_enabled'    => '1',
		'smtp_provider'   => 'inexistente',
		'smtp_host'       => ' SSL://Smtp.Hostinger.com:465 ',
		'smtp_port'       => '99999',
		'smtp_encryption' => 'ssl',
		'smtp_auth'       => '1',
		'smtp_username'   => 'contato@cliente.com.br',
		'smtp_password'   => '',
		'smtp_from_email' => 'não é e-mail',
		'smtp_from_name'  => '<b>Cliente</b>',
	),
	$current
);
check( 'provedor desconhecido vira "other"', 'other' === $saved['smtp_provider'] );
check( 'servidor perde esquema, porta e maiúsculas', 'smtp.hostinger.com' === $saved['smtp_host'] );
check( 'porta inválida volta ao padrão da criptografia', 465 === $saved['smtp_port'] );
check( 'senha vazia mantém a salva', $cipher === $saved['smtp_password'] );
check( 'remetente inválido é descartado', '' === $saved['smtp_from_email'] );
check( 'nome do remetente sem HTML', 'Cliente' === $saved['smtp_from_name'] );

$saved = WPFV_SMTP::sanitize_for_save( array( 'smtp_encryption' => 'xpto', 'smtp_password' => "nova\nsenha" ), $current );
check( 'criptografia desconhecida vira TLS na 587', 'tls' === $saved['smtp_encryption'] && 587 === $saved['smtp_port'] );
check( 'senha nova é cifrada sem quebras de linha', 'novasenha' === WPFV_SMTP::decrypt( $saved['smtp_password'] ) );
check( 'desmarcado fica desligado', false === $saved['smtp_enabled'] && false === $saved['smtp_auth'] );

// Runtime settings.
$runtime = WPFV_SMTP::from_global( array( 'smtp_enabled' => true, 'smtp_host' => 'smtp.x.com', 'smtp_port' => 587, 'smtp_username' => 'a@x.com', 'smtp_password' => WPFV_SMTP::encrypt( 'p' ) ) );
check( 'configuração completa está pronta', WPFV_SMTP::is_ready( $runtime ) );
check( 'remetente padrão é o usuário', 'a@x.com' === WPFV_SMTP::from_email( $runtime ) );
check( 'nome padrão é o do site', 'Cliente & Cia' === WPFV_SMTP::from_name( $runtime ) );
$runtime['password'] = '';
check( 'sem senha não está pronta', ! WPFV_SMTP::is_ready( $runtime ) );
$runtime['auth'] = false;
check( 'sem autenticação dispensa a senha', WPFV_SMTP::is_ready( $runtime ) );
$runtime['enabled'] = false;
check( 'desligado não está pronto', ! WPFV_SMTP::is_ready( $runtime ) );

// Transcript redaction.
check( 'comandos do cliente são descartados', '' === WPFV_SMTP::redact_line( "CLIENT -> SERVER: dGVzdGU=\n" ) && '' === WPFV_SMTP::redact_line( 'CLIENT -> SERVER: AUTH PLAIN AGE=' ) );
check( 'respostas do servidor são mantidas', 'SERVER -> CLIENT: 535 5.7.8 Error' === WPFV_SMTP::redact_line( "SERVER -> CLIENT: 535 5.7.8 Error\r\n" ) );

// Hints.
$settings = array( 'host' => 'smtp.x.com', 'port' => 587, 'encryption' => 'tls' );
$base     = "Connection: opening to smtp.x.com:587, timeout=20, options=array()\nSERVER -> CLIENT: 250-STARTTLS\n";
check( 'Microsoft 365 com SMTP AUTH desligado', false !== strpos( WPFV_SMTP::hint( $base . 'SERVER -> CLIENT: 535 5.7.139 Authentication unsuccessful, SmtpClientAuthentication is disabled for the Tenant.', $settings ), 'Microsoft 365' ) );
check( 'Google pede senha de app', false !== strpos( WPFV_SMTP::hint( $base . 'SERVER -> CLIENT: 534-5.7.9 Application-specific password required.', $settings ), 'senha de app' ) );
check( 'senha errada', false !== strpos( WPFV_SMTP::hint( $base . 'SMTP ERROR: Password command failed: 535 5.7.8 Error: authentication failed', $settings ), 'Usuário ou senha' ) );
check( 'remetente recusado', false !== strpos( WPFV_SMTP::hint( $base . 'SERVER -> CLIENT: 554 5.2.252 SendAsDenied; a@x.com not allowed', $settings ), 'remetente' ) );
check( 'porta bloqueada (tempo esgotado)', false !== strpos( WPFV_SMTP::hint( 'SMTP ERROR: Failed to connect to server: Connection timed out (110)', $settings ), 'tempo limite' ) );
check( 'conexão recusada', false !== strpos( WPFV_SMTP::hint( 'SMTP ERROR: Failed to connect to server: Connection refused (111)', $settings ), 'recusada' ) );
check( 'certificado inválido', false !== strpos( WPFV_SMTP::hint( 'stream_socket_enable_crypto(): SSL operation failed with code 1. error:0A000086:SSL routines::certificate verify failed', $settings ), 'certificado' ) );
check( 'servidor inexistente', false !== strpos( WPFV_SMTP::hint( 'php_network_getaddresses: getaddrinfo for smtp.x.com failed: Name or service not known', $settings ), 'não foi encontrado' ) );
check( 'destinatário recusado', false !== strpos( WPFV_SMTP::hint( $base . 'SMTP Error: The following recipients failed: b@y.com: 550 5.1.1 User unknown', $settings ), 'destinatário' ) );
check( 'timeout=20 e STARTTLS da conversa normal não disparam dica errada', false !== strpos( WPFV_SMTP::hint( $base . 'SERVER -> CLIENT: 552 Message size exceeds', $settings ), 'Não foi possível enviar' ) );
check( 'endereço inválido com ou sem SMTP', false !== strpos( WPFV_SMTP::hint( 'Invalid address:  (From): wordpress@localhost', null ), 'inválido' ) && false !== strpos( WPFV_SMTP::hint( 'Invalid address:  (to): x', $settings ), 'inválido' ) );
check( 'falha do mail() da hospedagem', false !== strpos( WPFV_SMTP::hint( 'Could not instantiate mail function.', null ), 'Contatos › Configurações › E-mail' ) );

// Who sent the failed message.
$enabled = array( 'host' => 'smtp.x.com', 'port' => 587, 'encryption' => 'tls', 'enabled' => true );
$off     = array_merge( $enabled, array( 'enabled' => false ) );
check( 'falha pelo SMTP do plugin usa a conversa', false !== strpos( WPFV_SMTP::failure_hint( $base . 'SMTP ERROR: Password command failed: 535 5.7.8', $enabled, true, array() ), 'Usuário ou senha' ) );
check( 'outro plugin de SMTP: aponta para o registro dele', false !== strpos( WPFV_SMTP::failure_hint( 'Could not instantiate mail function.', $off, false, array( 'WP Mail SMTP' ) ), 'feito por WP Mail SMTP' ) );
check( 'outro plugin com o SMTP do FormVault ligado também aponta para ele', false !== strpos( WPFV_SMTP::failure_hint( 'x', $enabled, false, array( 'FluentSMTP' ) ), 'FluentSMTP' ) );
check( 'SMTP ligado mas incompleto', false !== strpos( WPFV_SMTP::failure_hint( 'x', $enabled, false, array() ), 'incompleto' ) );
check( 'senha ilegível', false !== strpos( WPFV_SMTP::failure_hint( 'x', $enabled, false, array(), true ), 'não pôde ser lida' ) );
check( 'sem SMTP e sem outro plugin: envio da hospedagem', false !== strpos( WPFV_SMTP::failure_hint( 'Could not instantiate mail function.', $off, false, array() ), 'mail() do PHP' ) );

// Presets.
$presets = WPFV_SMTP::presets();
check( 'modelo cPanel usa o domínio do site sem www', 'mail.cliente.com.br' === $presets['cpanel']['host'] );
check( 'modelos com porta e criptografia coerentes', 465 === $presets['hostinger']['port'] && 'ssl' === $presets['hostinger']['encryption'] && 587 === $presets['microsoft365']['port'] && 'tls' === $presets['google']['encryption'] );

echo $failures ? "\n$failures falha(s).\n" : "\nTodos os testes passaram.\n";
exit( $failures ? 1 : 0 );

# Instruções para agentes

Plugin WordPress que registra, valida, armazena e entrega formulários criados
em código. O `README.md` é a documentação de uso; este arquivo resume o que um
agente precisa saber antes de alterar o plugin ou integrar um tema a ele.

## Estrutura

- `wp-formvault.php`: cabeçalho, constantes, `require_once` e o helper
  `wpfv_form_hidden_fields()`.
- `includes/`: uma classe por arquivo (`class-*.php`), instanciadas em
  `includes/class-plugin.php`.
- `public/js/attribution.js`: envio AJAX, atribuição, reCAPTCHA, validação de
  telefone/e-mail, anexos e renovação de tokens de todos os formulários com
  `data-wpfv-form`.
- `includes/class-updater.php`: atualizações pelo painel a partir dos releases do GitHub.
- `includes/class-smtp.php`: envio de **todos** os e-mails do site por SMTP
  (`phpmailer_init`), senha cifrada, diagnóstico de falhas e e-mail de teste
  (aba **E-mail** em Contatos > Configurações).
- `admin/`: painel (**Contatos**).
- `tests/`: testes Node do classificador de atribuição.
- `LICENSE`: texto da GPL v2 (a licença do cabeçalho). Vai no ZIP; não o
  coloque no `.gitattributes` com `export-ignore`.

## Integrar um formulário (tema ou outro plugin)

1. Registre o esquema pelo filtro `wpfv_registered_forms`. O `name` de cada
   controle HTML deve ser igual à chave do campo; em `select`, o `value` enviado
   deve coincidir exatamente com um item de `options`.
2. Na marcação, use `data-wpfv-form="<id>"` e chame
   `wpfv_form_hidden_fields( '<id>' )` dentro do `<form>`.
3. Não substitua o envio do plugin por um `fetch` próprio. Para reagir ao
   resultado, escute o evento `wpfv:success` no formulário. O plugin chama
   `form.reset()` antes desse evento; capture os valores no `submit` (fase de
   captura) se precisar deles depois.
4. O botão de envio tem o `textContent` trocado por "Enviando…" e restaurado:
   use somente texto nele, sem ícones ou elementos filhos.
5. Não use `novalidate` sem reproduzir a validação do navegador; sem ela, um
   envio vazio chega ao servidor.
6. Em campos `email`, imprima label e placeholder com `wpfv_field_label()` e
   `wpfv_field_placeholder()` e declare `corporate_label` (e, se quiser,
   `corporate_placeholder`) no esquema: o plugin troca os textos quando
   "Exigir e-mail corporativo" está ativo e valida o e-mail enquanto o
   visitante digita. Não reproduza essa lógica no tema.
7. Os scripts do plugin carregam com `defer` (1.14.1). Script do tema que
   dependa de `wp-formvault-attribution` também precisa de `defer`; se for
   bloqueante, o WordPress tira o `defer` dos scripts do plugin.

## Cache de página: problema conhecido e correção

**Sintoma:** com todos os campos preenchidos, o formulário mostra "Revise os
campos obrigatórios e tente novamente." e a resposta de `admin-ajax.php` é
HTTP 422 com `"fields":[]`. Ou, pior: o visitante vê sucesso, mas nenhum envio
aparece em **Contatos > Envios**.

**Causa:** o HTML guardado por um cache de página traz um `wpfv_nonce` de outro
usuário (cópia anônima entregue a quem está logado) ou vencido (12–24 h), e um
`wpfv_started_at` que pode ter mais de 24 h (`MAX_FORM_AGE`). O nonce inválido
gera a recusa; o marcador vencido faz `WPFV_Antispam::early_check()` descartar o
envio silenciosamente.

**Correção (1.11.0):** `includes/class-form-tokens.php` expõe
`admin-ajax.php?action=wpfv_form_tokens`, sem cache, e `attribution.js` o chama
na primeira interação e antes de cada envio. As regras do marcador temporal
estão documentadas na classe e no README ("Cache de página e tokens de
segurança").

Ao alterar o plugin:

- Preserve essa renovação em qualquer novo fluxo de envio; não volte a confiar
  somente nos valores impressos no HTML.
- Não deixe a renovação contornar o tempo mínimo de preenchimento para
  marcadores ausentes ou forjados.
- Ao diagnosticar "Revise os campos" com `fields` vazio, verifique primeiro
  nonce e cache antes de procurar erro nos campos.

Ao integrar um tema: não crie endpoints próprios para renovar tokens. Se
precisar suportar versões anteriores à 1.11.0, condicione o contorno a
`! class_exists( 'WPFV_Form_Tokens' )`.

## Proteções que descartam envios em silêncio

Para não confundir com perda de dados ao testar: honeypot preenchido, envio
em menos de 2 s, marcador temporal inválido ou vencido, mais de 5 envios por
IP em 10 minutos e payload idêntico em 10 minutos respondem "sucesso" sem
gravar (`submission_id` igual a `0`). Use dados diferentes a cada teste.

## SMTP

- O SMTP vale para todo `wp_mail()` do site, não só para os formulários. Não
  restrinja ao FormVault: o objetivo é dispensar plugins de SMTP de terceiros.
- A senha nunca volta para o navegador nem vai para logs. Fica cifrada com
  `sodium_crypto_secretbox` (chave derivada de `wp_salt( 'auth' )`) ou vem da
  constante `WPFV_SMTP_PASSWORD`. Não troque por `sanitize_text_field()`, que
  altera senhas com `<`, `%` ou espaços.
- A conversa com o servidor é coletada com `SMTPDebug = 3`, e as linhas
  `CLIENT -> SERVER` são descartadas porque levam credenciais e o conteúdo da
  mensagem. Preserve esse filtro ao mexer no diagnóstico.
- As mensagens de erro do PHPMailer chegam traduzidas pelo WordPress; as dicas
  de `WPFV_SMTP::hint()` dependem das respostas do servidor na conversa, que
  não são traduzidas. Teste novas regras em `tests/smtp_test.php`.
- Falhas da notificação do formulário são registradas pela integração de
  e-mail (`begin_own_delivery()`/`end_own_delivery()`); as demais, pelo
  `wp_mail_failed` do módulo, com origem `email` nos logs.
- Outro plugin de SMTP com o SMTP do módulo desligado é um uso válido.
  Nesse caso, `failure_hint()` aponta para o plugin responsável
  (`conflicts()`), em vez de culpar o `mail()` da hospedagem. O e-mail de
  teste só vale quando o `configure()` do módulo rodou (`$configured`).

## Comandos

- PHP: `find . -name '*.php' -not -path './packages/*' -print0 | xargs -0 -n1 php -l`
- JavaScript: `node --check public/js/attribution.js && node --check admin/js/admin.js && node --test tests/attribution.test.js`
- SMTP: `php tests/smtp_test.php`
- Pacote: `./package.sh` (depois do commit; usa `git archive`).

## Versão

Ao alterar o comportamento, incremente `Version:` e `WPFV_VERSION` em
`wp-formvault.php` juntos. O workflow `.github/workflows/release.yml` publica o
release ao detectar a nova versão na `main`.

Os sites recebem atualizações desse release pelo painel do WordPress
(`includes/class-updater.php`, cabeçalho `Update URI`). Não remova o
`Update URI` nem mude o nome do ZIP (`wp-formvault-X.Y.Z.zip`) ou o prefixo
`v` da tag sem ajustar o verificador; a tag precisa coincidir com `Version:`.

# WP FormVault

Plugin WordPress para registrar, validar e armazenar contatos enviados por formulários criados em código. E-mail e webhook são integrações principais; Pipedrive e Brevo são opcionais. Desde a 1.15.0, o plugin também envia todos os e-mails do site por SMTP, sem plugin de SMTP de terceiros ([E-mail de envio (SMTP)](#e-mail-de-envio-smtp)).

## Gerar o ZIP para instalação

Após fazer o commit das alterações, execute `./package.sh` na raiz do repositório. O script cria `wp-formvault-VERSÃO.zip` com a pasta interna `wp-formvault/`, usando apenas os arquivos do commit atual. O ZIP não inclui `.git`, o script de empacotamento nem os arquivos de configuração do Git. O `LICENSE` vai junto.

## Atualizações automáticas

Desde a versão 1.12.0, o WordPress mostra as novas versões do plugin em **Painel > Atualizações** e na tela **Plugins**, como em qualquer plugin do diretório oficial, e permite atualizar com um clique ou ativar as atualizações automáticas.

- O cabeçalho `Update URI: https://github.com/brunoalbim/wp-formvault` faz o WordPress não consultar o WordPress.org para este plugin; `includes/class-updater.php` responde à verificação com o release mais recente do GitHub (ignorando rascunhos e pré-lançamentos) e instala o ZIP `wp-formvault-X.Y.Z.zip` anexado pelo workflow de release.
- A consulta ao GitHub fica em cache por 12 horas (1 hora após uma falha). **Verificar novamente** em **Painel > Atualizações**, ou o link **Verificar atualizações** na linha do plugin, ignora o cache.
- "Ver detalhes" mostra as notas dos últimos releases, e os requisitos de WordPress/PHP são lidos do cabeçalho da versão publicada.
- Instalações anteriores à 1.12.0 não têm o verificador: instale a 1.12.0 manualmente uma vez; daí em diante as atualizações aparecem no painel.

Para publicar uma atualização, basta incrementar `Version:` e `WPFV_VERSION` e levar a alteração para a `main`: o release criado pelo workflow é o que os sites recebem.

## Implementação de um formulário

### 1. Registrar o esquema

Use um identificador único e declare todos os campos que poderão ser recebidos. O atributo `name` de cada controle HTML deve ser igual à chave registrada.

```php
add_filter( 'wpfv_registered_forms', function ( $forms ) {
	$forms['example_contact'] = array(
		'name'              => 'Formulário de contato',
		'description'       => 'Contato geral do site.',
		'redirect_fragment' => 'contact',
		'fields'            => array(
			'name'    => array( 'label' => 'Nome', 'type' => 'text', 'required' => true ),
			'email'   => array( 'label' => 'E-mail', 'type' => 'email', 'required' => true ),
			'phone'   => array( 'label' => 'Telefone', 'type' => 'tel', 'required' => false ),
			'subject' => array(
				'label'    => 'Assunto',
				'type'     => 'select',
				'required' => true,
				'options'  => array( 'Comercial', 'Suporte', 'Outro' ),
			),
			'message' => array( 'label' => 'Mensagem', 'type' => 'textarea', 'required' => true ),
		),
	);

	return $forms;
} );
```

Tipos aceitos: `text`, `textarea`, `email`, `tel`, `url`, `integer`, `checkbox`, `select`, `hidden` e `file`. Em `select`, `options` é uma lista dos valores permitidos; o `value` enviado pelo HTML deve coincidir exatamente com um item dessa lista.

### E-mail corporativo: label e validação imediata

Em **Contatos > Formulários > Validações**, a opção **Exigir e-mail corporativo** bloqueia domínios, sufixos e palavras configurados. Com ela ativa:

- os campos `email` do formulário passam a usar `corporate_label` (padrão "E-mail corporativo") e `corporate_placeholder` (padrão: o mesmo `placeholder`); desativada, voltam a `label` e `placeholder`. O painel de envios, as notificações e os mapeamentos usam o label efetivo;
- o script do plugin mostra a mensagem configurada logo abaixo do campo enquanto o visitante digita (após uma pausa de 400 ms) e ao sair dele, e a remove quando o e-mail passa a ser aceito. O envio continua validado no navegador e no servidor.

```php
'email' => array(
	'label'                 => 'E-mail',
	'corporate_label'       => 'E-mail Corporativo',
	'placeholder'           => 'Digite seu melhor e-mail',
	'corporate_placeholder' => 'Digite seu e-mail corporativo',
	'type'                  => 'email',
	'required'              => true,
),
```

Na marcação, imprima o label e o placeholder pelos helpers, para que acompanhem a opção sem alterar o tema:

```php
<label for="contato-email"><?php echo esc_html( wpfv_field_label( 'example_contact', 'email', 'E-mail' ) ); ?></label>
<input id="contato-email" type="email" name="email" placeholder="<?php echo esc_attr( wpfv_field_placeholder( 'example_contact', 'email' ) ); ?>" required>
```

`wpfv_requires_corporate_email( $form_id )` informa se a opção está ativa. Os helpers existem a partir da 1.14.0; proteja-os com `function_exists()` se o tema precisar funcionar com versões anteriores. As mensagens de erro de campo usam `.wpfv-field-error`, criado pelo script dentro do elemento pai do campo e ligado a ele por `aria-describedby`.

### Campos de arquivo (anexos)

Declare um campo `file` para receber um arquivo por campo. Use `accept` com as extensões permitidas e `max_size` com o limite em MB:

```php
'curriculo' => array(
	'label'    => 'Currículo',
	'type'     => 'file',
	'required' => true,
	'accept'   => array( 'pdf', 'docx' ),
	'max_size' => 5,
),
```

- Sem `accept`, somente PDF é aceito; sem `max_size`, o limite é 5 MB. O limite efetivo nunca passa do limite de upload do servidor (`upload_max_filesize`/`post_max_size`).
- Somente extensões permitidas pelo WordPress são aceitas, e o tipo é conferido pelo conteúdo real do arquivo. Extensões executáveis ou com script (PHP, HTML, SVG, JS etc.) são sempre recusadas, mesmo se declaradas.
- A marcação precisa de `enctype="multipart/form-data"` e de `<input type="file" name="curriculo">`. O script do plugin preenche `accept` quando ausente, valida tipo e tamanho antes do envio e mostra as mensagens de erro de cada campo devolvidas pelo servidor.
- O arquivo fica em uma pasta privada (`wp-content/uploads/wpfv-private/`, protegida por `.htaccess`, `web.config` e `index.php`) com nome aleatório. Em Nginx, bloqueie também essa pasta na configuração do servidor ou mova-a para fora da raiz pública com o filtro `wpfv_attachments_dir`.
- Em **Contatos > Envios**, o detalhe do envio lista os anexos com download restrito a administradores. O campo do envio guarda apenas o nome do arquivo, que é o que CRMs e mapeamentos recebem.
- **Entregas:** o e-mail de notificação leva os arquivos anexados (até 20 MB somados por mensagem, ajustável pelo filtro `wpfv_email_attachments_max_bytes`; acima disso, o e-mail indica que o arquivo deve ser baixado no painel). O webhook recebe os arquivos em `form.attachments` (ver abaixo). Pipedrive, Brevo e RD CRM não recebem arquivos.
- **Retenção:** em **Contatos > Configurações > Anexos**, o prazo de retenção vale para os anexos de todos os formulários. Vazio mantém os arquivos sem prazo. Após o prazo, a limpeza diária apaga o arquivo e mantém no envio somente nome, tamanho e data. Excluir um envio apaga seus anexos; envios em spam são apagados com os anexos após 90 dias.

### 2. Criar a marcação

```php
<form
	action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
	method="post"
	data-wpfv-form="example_contact"
>
	<?php wpfv_form_hidden_fields( 'example_contact' ); ?>

	<input type="text" name="name" required>
	<input type="email" name="email" required>
	<input type="tel" name="phone">
	<select name="subject" required>
		<option value="">Selecione</option>
		<option value="Comercial">Comercial</option>
		<option value="Suporte">Suporte</option>
		<option value="Outro">Outro</option>
	</select>
	<textarea name="message" required></textarea>
	<button type="submit">Enviar</button>
</form>
```

O helper adiciona `action`, ID do formulário, nonce, marcador temporal assinado e honeypot. O atributo `data-wpfv-form` habilita envio AJAX, avaliação do reCAPTCHA quando configurado e captura automática de página, UTMs, referenciador e identificadores de anúncio (`gclid`, `gbraid`, `wbraid`, `msclkid`, `ttclid` e `fbclid`). Sem JavaScript, o envio continua funcionando por `admin-post.php`, mas a atribuição não é inferida e um formulário protegido pelo reCAPTCHA sem token será colocado em quarentena.

Os scripts do plugin (`wp-formvault-attribution-classifier` e `wp-formvault-attribution`) carregam no rodapé com `defer` desde a 1.14.1: não bloqueiam a leitura do HTML e rodam antes do `DOMContentLoaded`, na ordem das dependências. Um script do tema que dependa de `wp-formvault-attribution` deve usar `array( 'strategy' => 'defer', 'in_footer' => true )`; com um dependente bloqueante, o WordPress volta a carregar os dois scripts do plugin de forma bloqueante.

### 3. Configurar e testar

1. Ative o plugin e acesse **Contatos > Formulários**.
2. Configure armazenamento, notificação, webhook e validações.
3. Integrações opcionais só aparecem após cadastrar suas credenciais em **Contatos > Configurações**.
4. Faça um envio e confirme o registro em **Contatos > Envios**.

Em **Contatos > Envios**, marque as caixas de seleção dos envios (ou a do cabeçalho, para todos os da página), escolha **Ações em massa > Excluir** e clique em **Aplicar** para excluir vários de uma vez. Assim como a exclusão individual, a ação apaga anexos, entregas e logs de cada envio e não pode ser desfeita; os filtros ativos são mantidos após a exclusão.

Somente campos declarados no esquema são processados. Não inclua credenciais, URLs ou dados específicos de cliente no código reutilizável.

## E-mail de envio (SMTP)

Em **Contatos > Configurações > E-mail**, o plugin passa a enviar **todos** os e-mails do site, e não só as notificações dos formulários: WooCommerce, recuperação de senha e avisos do WordPress também. O envio usa o servidor SMTP da caixa de e-mail, com usuário e senha, pelo PHPMailer que já vem no WordPress (gancho `phpmailer_init`). Desligado, o WordPress volta ao envio padrão da hospedagem (função `mail()` do PHP).

| Campo | Uso |
|---|---|
| Provedor | Preenche servidor, porta e criptografia: Hostinger (`smtp.hostinger.com`, 465, SSL), hospedagem com cPanel (`mail.<domínio>`, 465, SSL), Gmail/Google Workspace (`smtp.gmail.com`, 587, TLS), Microsoft 365 (`smtp.office365.com`, 587, TLS) ou Outro. |
| Servidor, porta, criptografia | SSL na porta 465 ou TLS (STARTTLS) na 587. "Nenhuma" só para servidores da própria rede. |
| Usuário e senha | Normalmente o e-mail completo e a senha da caixa. A senha fica criptografada no banco (chave derivada de `AUTH_KEY` e `AUTH_SALT`) e nunca volta para o navegador. |
| E-mail do remetente | Todos os e-mails saem com este endereço (padrão: o usuário). A maioria dos servidores recusa remetente diferente da conta autenticada. O `Reply-To` das notificações continua sendo quem preencheu o formulário. |
| Nome do remetente | Usado quando o e-mail mantém o nome padrão "WordPress" (padrão: nome do site). Nomes definidos por outros plugins, como o da loja no WooCommerce, são mantidos. |

**Senha no `wp-config.php`.** Com `define( 'WPFV_SMTP_PASSWORD', '…' );`, a senha não fica no banco nem nos backups dele; o campo da tela fica bloqueado. Se as chaves `AUTH_KEY`/`AUTH_SALT` mudarem, a senha salva no banco deixa de ser lida. Isso acontece, por exemplo, ao migrar o site do preview para a produção com o UpdraftPlus, que não leva o `wp-config.php`. O painel avisa em todas as telas, e os e-mails voltam ao envio padrão da hospedagem até a senha ser digitada de novo.

**E-mail de teste.** O card **E-mail de teste** envia uma mensagem com os dados da tela, mesmo sem salvar. Em caso de falha, mostra o erro, a causa provável (senha recusada, senha de app do Google, SMTP AUTH desativado no Microsoft 365, porta bloqueada pela hospedagem, certificado, remetente recusado, criptografia trocada com a porta) e a conversa com o servidor, sem os comandos do cliente, que levam a senha e o conteúdo da mensagem.

**Falhas no dia a dia.** Toda falha do `wp_mail()`, com ou sem SMTP, fica em **Logs** (origem `email`) com a causa provável e a conversa com o servidor. Na notificação de um formulário, o mesmo diagnóstico aparece no histórico de entregas do envio, que pode ser reenviado.

**Outro plugin de SMTP.** Para usar um recurso que o WP FormVault não tem, como envio por API (Amazon SES, SendGrid), OAuth ou registro de todos os envios, mantenha o SMTP desta aba **desligado** e ative o outro plugin. O WP FormVault continua gravando os envios e mandando as notificações pelo `wp_mail()`, e o outro plugin as entrega. Se uma notificação falhar, o histórico do envio e os Logs indicam o plugin responsável, e a causa fica no registro dele. A aba identifica WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP e qualquer código que substitua `wp_mail()`. Com o SMTP desta aba ligado ao mesmo tempo, ela avisa do conflito, e o e-mail de teste informa que não passou pelo SMTP da tela. Não ligue os dois: o resultado depende da combinação.

**Limites de provedor.**
- Gmail e Google Workspace não aceitam a senha normal da conta: use uma senha de app (exige verificação em duas etapas).
- No Microsoft 365, a autenticação por senha no SMTP precisa estar habilitada pelo administrador, e a Microsoft está desligando esse recurso. O envio por OAuth (Microsoft 365 e Google) está previsto para uma versão futura.
- Se a hospedagem bloquear conexões de saída nas portas 465 e 587, o teste acusa o tempo esgotado. Nesse caso, peça a liberação à hospedagem.

O filtro `wpfv_smtp_timeout` ajusta o tempo limite da conexão (padrão: 20 s) e a ação `wpfv_smtp_configured` recebe o PHPMailer já configurado, para ajustes como `SMTPOptions`.

## Cache de página e tokens de segurança

`wpfv_form_hidden_fields()` imprime no HTML um nonce (`wpfv_nonce`) e um marcador temporal assinado (`wpfv_started_at` e `wpfv_started_sig`). Quando um plugin de cache (LiteSpeed, WP Rocket, W3TC, cache do servidor ou CDN) entrega uma cópia guardada da página, esses valores podem não valer para o visitante:

| Situação | Sintoma sem a correção |
|---|---|
| Cópia anônima entregue a um usuário logado (o nonce depende do usuário) | Envio recusado com "Revise os campos obrigatórios e tente novamente." (HTTP 422, `fields` vazio) |
| Cópia com mais de 12–24 h (o nonce expirou) | O mesmo erro acima |
| Cópia com mais de 24 h (`MAX_FORM_AGE`) | Envio **descartado sem aviso**: o visitante vê sucesso, mas nada é gravado |

Desde a versão 1.11.0, o script do plugin resolve isso sozinho em todo formulário com `data-wpfv-form`: na primeira interação com o formulário e logo antes de cada envio AJAX, ele consulta `admin-ajax.php?action=wpfv_form_tokens` (resposta com `nocache_headers()`) e substitui os três valores. O endpoint:

- gera um nonce novo para o usuário da requisição;
- mantém o marcador temporal original quando a assinatura é válida e ele ainda tem mais de 1 h de validade, preservando a medição do tempo mínimo de preenchimento;
- quando a assinatura é válida, mas o marcador está vencido ou perto de vencer, emite um marcador que já cumpre o tempo mínimo, em vez de deixar o envio ser descartado;
- quando a assinatura falta ou é inválida, emite um marcador com o horário atual.

Requisitos e observações:

- Mantenha `wp-admin/admin-ajax.php` fora de qualquer cache. Os plugins de cache já fazem isso por padrão; confira em regras de CDN e de servidor.
- Não é preciso, e não é recomendado, criar no tema um endpoint próprio para renovar esses tokens. Para verificar se o plugin instalado tem a correção, use `class_exists( 'WPFV_Form_Tokens' )`.
- Envios sem JavaScript continuam usando os valores do HTML e por isso seguem sujeitos ao cache; em páginas cacheadas, prefira manter o envio AJAX.
- Para diagnosticar, veja na aba de rede a resposta de `admin-ajax.php`: `"status":"invalid"` com `fields` vazio indica nonce inválido; `fields` preenchido indica erro de validação de campo.

## Proteção antispam

As proteções locais são automáticas: honeypot, tempo mínimo de preenchimento, limite de cinco envios por IP a cada dez minutos e supressão de payloads idênticos por dez minutos. Para o rate limit, o plugin usa somente um identificador criptográfico do IP. O IP bruto não é persistido pelo plugin; quando o reCAPTCHA está ativo, ele é enviado ao Google como contexto da avaliação, o que deve ser refletido na política de privacidade do site.

Para habilitar o Google Cloud reCAPTCHA baseado em pontuação:

1. No projeto Google Cloud pertencente ao cliente, crie uma chave reCAPTCHA para website baseada em pontuação e autorize o hostname do site.
2. Crie uma API key restrita à API reCAPTCHA Enterprise.
3. Em **Contatos > Configurações > Antispam**, informe Project ID, site key e API key.
4. Em **Contatos > Formulários**, abra a aba **Antispam**, habilite o reCAPTCHA e comece com score mínimo `0.5`.

Em **Configurações > Antispam**, o botão **Testar conexão** consulta a API com as credenciais já salvas e um token deliberadamente inválido. Um retorno de token inválido confirma o acesso do servidor à API; o teste não valida o JavaScript, o domínio nem o score de um envio real. Cada clique faz uma avaliação no Google e pode contar na cota. O campo **API key** exige uma chave de API do Google Cloud vinculada ao Project ID, não a chave secreta legada exibida para integrações de terceiros.

Envios abaixo do score, com token inválido ou com erro permanente de configuração são armazenados com status **Spam** e não acionam e-mail, webhook ou CRM. O visitante recebe a mesma confirmação neutra de um envio legítimo. Um administrador pode revisar o registro e usar **Aprovar como legítimo** para liberar as integrações. O spam é excluído automaticamente após 90 dias.

Falhas transitórias de rede, HTTP 429 ou erros 5xx do Google usam somente as proteções locais e aparecem como estado degradado no painel. Erros de credencial colocam o envio em quarentena para não desabilitar a proteção silenciosamente. Valide primeiro em homologação e monitore a distribuição dos scores por 7–14 dias antes de tornar o limiar mais rigoroso.

Quando a API do Google devolver HTTP 400, 401 ou 403, o diagnóstico com status HTTP, códigos de erro e mensagem curta sanitizada aparecerá em **Contatos > Configurações > Antispam**, no detalhe dos novos envios em quarentena e nos logs. O plugin omite as chaves e o token da mensagem antes de armazená-la.

Se o site usa Content Security Policy, adicione `https://www.google.com/recaptcha/` e `https://www.gstatic.com/recaptcha/` a `script-src`, `https://www.google.com/recaptcha/` e `https://recaptcha.google.com/recaptcha/` a `frame-src`, e `https://www.google.com/recaptcha/` a `connect-src`. Revise também a política de privacidade do site antes da ativação.

## Atribuição de origem

O plugin classifica a origem no navegador usando, nesta ordem, UTMs explícitas, identificadores de clique, referenciador externo e acesso direto. A primeira atribuição e a última atribuição não direta ficam em um cookie por 90 dias; um retorno direto não apaga uma campanha anterior.

O valor original de `utm_source` é preservado. Uma segunda propriedade normalizada agrupa aliases conhecidos: por exemplo, `ig`, `instagram_feed` e `instragram` resultam em `normalized_source: instagram`. A mídia determina o canal no padrão usado pelo relatório da RD Station: `cpc` vira `Paid Search`, `organic` vira `Organic Search` e `social` vira `Social`.

Projetos podem ampliar os aliases em PHP sem alterar o plugin:

```php
add_filter( 'wpfv_attribution_source_aliases', function ( $sources ) {
	$sources['instagram']['aliases'][] = 'instagram_bio';
	$sources['parceiro'] = array(
		'family'  => 'referral',
		'aliases' => array( 'parceiro', 'portal_parceiro' ),
	);
	return $sources;
} );
```

As famílias aceitas são `search`, `social`, `email` e `referral`. O alias casa exatamente ou como prefixo separado por pontuação, espaço, hífen ou sublinhado; não há correspondência aproximada.

## Payload do webhook

O webhook envia o ID do formulário tanto em `source` quanto em `form.source`. Os campos do contato ficam isolados em `form.fields`, preservando os nomes configurados no mapeamento, inclusive espaços, acentos e letras maiúsculas. `form.page` identifica a página em que o envio aconteceu e `form.utm` contém a última atribuição não direta — ou Direct quando não houver outra origem.

```json
{
	"source": "example_contact",
	"form": {
		"source": "example_contact",
		"fields": {
			"Nome": "Maria",
			"E-mail": "maria@empresa.com"
		},
		"page": {
			"title": "Contato",
			"conversion_url": "https://example.com/contato/"
		},
		"utm": {
			"utm_source": "instagram_feed",
			"normalized_source": "instagram",
			"utm_medium": "cpc",
			"utm_channel": "Paid Search",
			"utm_campaign": "campanha-exemplo",
			"attribution_method": "utm"
		}
	}
}
```

Quando o envio tem anexos, `form.attachments` lista cada arquivo com o conteúdo em Base64 e o timeout da requisição passa a 30 segundos. Se o arquivo já foi removido pela retenção (por exemplo, num reenvio manual), `available` é `false` e `content_base64` é `null`. A assinatura `X-WP-FormVault-Signature` cobre o corpo inteiro, inclusive os arquivos.

```json
"attachments": [
	{
		"field": "curriculo",
		"name": "curriculo-maria.pdf",
		"mime_type": "application/pdf",
		"size": 182340,
		"sha256": "9f2c…",
		"available": true,
		"content_base64": "JVBERi0xLjQK…"
	}
]
```

### Envio de teste

Na aba **Webhook** de cada formulário, o botão **Enviar teste** manda um payload no mesmo formato de um envio real, com dados fictícios, sem precisar preencher o formulário nem salvar a tela: usa a URL, o segredo (ou o segredo salvo, se o campo estiver vazio) e o mapeamento que estão na tela. Os valores seguem o tipo de cada campo: texto aleatório, e-mail `teste+…@example.com`, telefone, URL, número, `"1"` para checkbox, a primeira opção para `select` e, para `file`, um `.txt` pequeno em `form.attachments`.

O teste é identificado por `"test": true` na raiz do JSON e pelo header `X-WP-FormVault-Test: 1`; `X-WP-FormVault-Submission` vem como `0` e o evento continua `form.submitted`. Nenhum contato é criado em Envios; o resultado aparece ao lado do botão (com o payload e a resposta) e fica registrado em **Logs**.

## Extensão

Novas integrações devem implementar `WPFV_Integration` e ser registradas pelo filtro `wpfv_integrations`. Para o envio por SMTP, veja o filtro `wpfv_smtp_timeout` e a ação `wpfv_smtp_configured` em [E-mail de envio (SMTP)](#e-mail-de-envio-smtp). O hook `wpfv_submission_stored` só é disparado depois que o envio passa pelas proteções antispam ou é aprovado manualmente.

## RD Station CRM v2

1. Crie um aplicativo no App Publisher da RD Station e cadastre como redirect URI a URL exibida em **Contatos > Configurações > Integrações > RD CRM**.
2. Salve o Client ID e Client Secret no plugin e clique em **Conectar** para concluir o OAuth2. O secret e os tokens salvos não voltam a ser exibidos.
3. Em **Contatos > Formulários**, abra a aba **RD CRM**, escolha funil, etapa e responsável, defina o título e mapeie obrigatoriamente nome e e-mail.
4. Use `name`, `email`, `phone` e `job_title` nos campos padrão de contato. No mapeamento **Empresa**, selecione **Nome da empresa** e, se desejar, descrição, site, endereço e campos personalizados retornados pelo RD CRM.

O card **Anotação no histórico**, exibido depois do mapeamento, permite montar uma mensagem multiline com variáveis dos campos registrados, como `{name}`, `{email}` e `{message}`. As variáveis do título da negociação e da anotação ficam recolhidas em **Usar variáveis**; ao abrir e clicar em uma delas, o plugin a insere na posição do cursor. Quando o modelo estiver preenchido, o plugin cria a anotação depois de abrir a negociação e confirmar o vínculo com o contato. Deixe o modelo vazio para não enviar anotações.

A empresa só é consultada quando o campo **Nome da empresa** está mapeado e preenchido no envio. O plugin procura uma empresa com o mesmo nome exato, atualiza seus outros campos mapeados ou cria uma nova empresa e associa seu ID ao contato e à negociação. Ao criar uma empresa, envia como responsável o usuário selecionado para a negociação; uma empresa já existente mantém seu responsável. Sem nome de empresa, o fluxo continua sem consultar nem cadastrar empresas.

Se a conta do RD CRM exigir campos personalizados, mapeie também esses campos e garanta que o formulário envie valores válidos. Os seletores de Contato, Empresa e Negociação consultam quais campos são obrigatórios. Em erros HTTP 422 de campo obrigatório de empresa, o plugin consulta a lista de campos para mostrar o nome e o slug; se o ID do erro não aparecer no catálogo, a mensagem lista os campos conhecidos pela conexão e orienta a conferir a conta vinculada ao OAuth. Campos de seleção múltipla são enviados como listas de valores.

Quando não houver um campo correspondente no formulário, escolha **Valor fixo** em **Campo do formulário ou valor fixo** e informe o conteúdo a enviar. Para um campo personalizado de seleção múltipla, escolha **Lista com um valor**; o plugin sugere esse formato quando o catálogo identifica o tipo. O valor precisa ser uma opção aceita pelo RD CRM. Mapeamentos existentes que usam campos do formulário continuam funcionando como antes.

Se **Testar conexão** ou os catálogos falharem, o painel mostra a operação, o status HTTP e o detalhe retornado pelo RD CRM. Consulte **Contatos > Logs** para o registro da falha (com o registro de eventos habilitado). Um `refresh_token` expirado ou revogado exige reconectar a integração em **Contatos > Configurações > Integrações**. As seleções de funil, etapa, responsável e mapeamentos já salvos são preservadas enquanto o catálogo estiver indisponível.

Falhas HTTP 429 ao consultar catálogos são temporárias: aparecem junto ao formulário e nos logs, sem manter um aviso de erro por 24 horas no topo de Configurações. Outros avisos salvos nessa página podem ser removidos por **Dispensar aviso**. As linhas de mapeamento que usam a mesma entidade compartilham uma única consulta de campos enquanto ela estiver em andamento, para reduzir chamadas repetidas à API.

Funis, etapas, responsáveis e campos do RD CRM consultados no painel ficam em transients do WordPress por 10 minutos. Sem cache de objetos persistente, os transients ficam no banco de dados do site; com cache de objetos persistente, ficam nesse cache. O botão **Atualizar dados do RD CRM** na aba RD CRM do formulário descarta os catálogos em cache e recarrega a página. Salve alterações pendentes antes de usá-lo. Reconectar, desconectar ou alterar as credenciais do RD CRM também invalida os catálogos. Falhas de consulta não são armazenadas em cache.

O plugin agenda uma verificação diária pelo WP-Cron para renovar o token mesmo sem novos envios. O WP-Cron executa tarefas quando há visitas ao site; se estiver desativado ou o site passar muitos dias sem visitas, configure uma chamada ao `wp-cron.php` pelo agendador do servidor. Depois de reconectar uma integração com token inválido, use **Testar conexão** para confirmar o acesso.

O access token é renovado automaticamente antes da expiração e uma resposta HTTP 401 provoca um único refresh e reenvio. Em cada envio, o plugin busca o contato pelo e-mail exato, atualiza ou cria o contato e abre uma negociação `ongoing` associada. Falhas ficam disponíveis no histórico de entregas para tentativa manual. Se somente a anotação falhar, o botão **Tentar novamente a anotação** reutiliza a negociação já criada. Nas demais etapas, como a API não fornece idempotência adequada a todo o fluxo, uma resposta perdida após uma criação remota ainda pode excepcionalmente causar duplicidade.

## Licença

GPL-2.0-or-later. O texto está em [LICENSE](LICENSE), que também vai no ZIP do plugin.

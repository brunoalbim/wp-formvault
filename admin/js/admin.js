( function () {
	'use strict';

	if ( typeof window.wpfvAdmin === 'undefined' ) {
		return;
	}

	document.querySelectorAll( '.wpfv-nav-tab' ).forEach( function ( tab ) {
		tab.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			const target = tab.getAttribute( 'href' );
			document.querySelectorAll( '.wpfv-nav-tab' ).forEach( function ( item ) {
				item.classList.toggle( 'nav-tab-active', item === tab );
			} );
			document.querySelectorAll( '.wpfv-tab-panel' ).forEach( function ( panel ) {
				panel.hidden = '#' + panel.id !== target;
			} );
			document.querySelectorAll( 'input[name="wpfv_active_tab"]' ).forEach( function ( input ) {
				input.value = target.slice( 1 );
			} );
			if ( window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', target );
			}
		} );
	} );

	const bulkForm = document.getElementById( 'wpfv-bulk-form' );
	if ( bulkForm ) {
		bulkForm.addEventListener( 'submit', function ( event ) {
			const action = bulkForm.querySelector( '[name="bulk_action"]' ).value;
			const selected = document.querySelectorAll( 'input[name="submission_ids[]"][form="wpfv-bulk-form"]:checked' ).length;
			if ( ! action ) {
				event.preventDefault();
				window.alert( 'Selecione uma ação em massa.' );
				return;
			}
			if ( ! selected ) {
				event.preventDefault();
				window.alert( 'Selecione ao menos um envio.' );
				return;
			}
			if ( 'delete' === action && ! window.confirm( 'Excluir ' + selected + ( 1 === selected ? ' envio' : ' envios' ) + ' e todo o histórico local associado? Esta ação não pode ser desfeita.' ) ) {
				event.preventDefault();
			}
		} );
	}

	if ( window.location.hash ) {
		const currentTab = document.querySelector( '.wpfv-nav-tab[href="' + window.location.hash + '"]' );
		if ( currentTab ) {
			currentTab.click();
		}
	}

	document.querySelectorAll( '.wpfv-insert-template-token' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			const target = document.getElementById( button.dataset.target );
			const picker = button.closest( '.wpfv-variable-picker' );
			const status = picker ? picker.querySelector( '.wpfv-variable-picker-status' ) : null;
			if ( ! target ) return;
			const start = typeof target.selectionStart === 'number' ? target.selectionStart : target.value.length;
			const end = typeof target.selectionEnd === 'number' ? target.selectionEnd : start;
			target.value = target.value.slice( 0, start ) + button.dataset.token + target.value.slice( end );
			target.focus();
			target.setSelectionRange( start + button.dataset.token.length, start + button.dataset.token.length );
			if ( status ) status.textContent = button.dataset.token + ' inserido.';
		} );
	} );

	document.querySelectorAll( '.wpfv-field-mapping' ).forEach( function ( mapping ) {
		const body = mapping.querySelector( 'tbody' );
		const template = mapping.querySelector( '.wpfv-mapping-template' );
		const addButton = mapping.querySelector( '.wpfv-add-mapping' );

		if ( ! body || ! template || ! addButton ) {
			return;
		}

		addButton.addEventListener( 'click', function () {
			const row = template.content.firstElementChild.cloneNode( true );
			body.appendChild( row );
			row.querySelector( '.wpfv-mapping-source' ).focus();
		} );

		mapping.addEventListener( 'click', function ( event ) {
			const removeButton = event.target.closest( '.wpfv-remove-mapping' );
			if ( ! removeButton ) {
				return;
			}
			const row = removeButton.closest( 'tr' );
			if ( row ) {
				row.remove();
			}
			if ( ! body.children.length ) {
				addButton.click();
			}
		} );
	} );

	document.querySelectorAll( '.wpfv-webhook-test' ).forEach( function ( box ) {
		const button = box.querySelector( '.wpfv-test-webhook' );
		const status = box.querySelector( '.wpfv-webhook-test-status' );
		const details = box.querySelector( '.wpfv-webhook-test-details' );
		const form = box.closest( 'form' );
		if ( ! button || ! status || ! form ) {
			return;
		}

		button.addEventListener( 'click', function () {
			const body = new URLSearchParams();
			body.append( 'action', 'wpfv_test_webhook' );
			body.append( '_ajax_nonce', window.wpfvAdmin.nonce );
			body.append( 'form_id', box.dataset.formId || '' );
			[ 'webhook_url', 'webhook_secret' ].forEach( function ( name ) {
				const input = form.querySelector( '[name="' + name + '"]' );
				body.append( name, input ? input.value : '' );
			} );
			form.querySelectorAll( '[name="webhook_source[]"], [name="webhook_target[]"]' ).forEach( function ( input ) {
				body.append( input.name, input.value );
			} );

			button.disabled = true;
			status.textContent = 'Enviando teste…';
			status.style.color = '';
			if ( details ) details.hidden = true;

			fetch( window.wpfvAdmin.ajaxUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString(),
				credentials: 'same-origin'
			} ).then( function ( response ) {
				return response.json();
			} ).then( function ( response ) {
				const data = response.data || {};
				status.textContent = data.message || ( response.success ? 'Teste enviado.' : 'Falha ao enviar o teste.' );
				status.style.color = response.success ? '#008a20' : '#b32d2e';
				if ( details && data.payload ) {
					details.querySelector( '.wpfv-webhook-test-payload' ).textContent = JSON.stringify( data.payload, null, 2 );
					details.querySelector( '.wpfv-webhook-test-response' ).textContent = ( data.code ? 'HTTP ' + data.code + '\n' : '' ) + ( data.body || '(sem corpo)' );
					details.hidden = false;
				}
			} ).catch( function () {
				status.textContent = 'Não foi possível concluir o teste. Tente novamente.';
				status.style.color = '#b32d2e';
			} ).finally( function () {
				button.disabled = false;
			} );
		} );
	} );

	function requestCatalog( catalog, extra ) {
		const body = new URLSearchParams( Object.assign( {
			action: 'wpfv_pipedrive_catalog',
			_ajax_nonce: window.wpfvAdmin.nonce,
			catalog: catalog
		}, extra || {} ) );

		return fetch( window.wpfvAdmin.ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
			credentials: 'same-origin'
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( response ) {
			if ( ! response.success ) {
				throw new Error( response.data && response.data.message ? response.data.message : 'Falha ao consultar o Pipedrive.' );
			}
			return response.data.items || [];
		} );
	}

	function fillSelect( select, items, placeholder ) {
		const selected = String( select.dataset.selected || select.value || '' );
		select.innerHTML = '';
		select.appendChild( new Option( placeholder, '' ) );
		items.forEach( function ( item ) {
			const option = new Option( item.label, item.value );
			option.selected = String( item.value ) === selected || String( item.legacy_value || '' ) === selected;
			select.appendChild( option );
		} );
	}

	function setStatus( message, isError ) {
		const status = document.getElementById( 'wpfv-pipedrive-catalog-status' );
		if ( status ) {
			status.textContent = message || '';
			status.style.color = isError ? '#b32d2e' : '';
		}
	}

	const pipeline = document.getElementById( 'wpfv-pipeline' );
	const stage = document.getElementById( 'wpfv-stage' );
	const fieldCache = {};
	const fieldRequests = {};

	function loadStages() {
		if ( ! pipeline || ! stage || ! pipeline.value ) {
			fillSelect( stage, [], '— Selecione o pipeline —' );
			return Promise.resolve();
		}
		stage.disabled = true;
		return requestCatalog( 'stages', { pipeline_id: pipeline.value } ).then( function ( items ) {
			fillSelect( stage, items, '— Selecione a etapa —' );
			stage.disabled = false;
		} ).catch( function ( error ) {
			stage.disabled = false;
			setStatus( error.message, true );
		} );
	}

	function loadFields( entity ) {
		if ( fieldCache[ entity ] ) {
			return Promise.resolve( fieldCache[ entity ] );
		}
		if ( fieldRequests[ entity ] ) {
			return fieldRequests[ entity ];
		}
		fieldRequests[ entity ] = requestCatalog( 'fields', { entity: entity } ).then( function ( items ) {
			fieldCache[ entity ] = items;
			delete fieldRequests[ entity ];
			return items;
		} ).catch( function ( error ) {
			delete fieldRequests[ entity ];
			throw error;
		} );
		return fieldRequests[ entity ];
	}

	function populateFieldRow( entitySelect ) {
		const target = entitySelect.closest( 'tr' ).querySelector( '.wpfv-pd-target' );
		if ( ! target ) {
			return;
		}
		target.disabled = true;
		loadFields( entitySelect.value ).then( function ( items ) {
			fillSelect( target, items, '— Selecione o campo —' );
			target.disabled = false;
		} ).catch( function ( error ) {
			target.disabled = false;
			setStatus( error.message, true );
		} );
	}

	if ( pipeline && stage ) {
		pipeline.addEventListener( 'change', function () {
			stage.dataset.selected = '';
			loadStages();
		} );

		requestCatalog( 'pipelines' ).then( function ( items ) {
			fillSelect( pipeline, items, '— Selecione o pipeline —' );
			setStatus( 'Pipelines, etapas e campos carregados diretamente do Pipedrive.', false );
			return loadStages();
		} ).catch( function ( error ) {
			setStatus( error.message, true );
		} );

		document.querySelectorAll( '.wpfv-pd-entity' ).forEach( function ( entitySelect ) {
			entitySelect.addEventListener( 'change', function () {
				const target = entitySelect.closest( 'tr' ).querySelector( '.wpfv-pd-target' );
				if ( target ) {
					target.dataset.selected = '';
				}
				populateFieldRow( entitySelect );
			} );
			populateFieldRow( entitySelect );
		} );
	}

	function requestRdCatalog( catalog, extra ) {
		const body = new URLSearchParams( Object.assign( { action: 'wpfv_rdcrm_catalog', _ajax_nonce: window.wpfvAdmin.nonce, catalog: catalog }, extra || {} ) );
		return fetch( window.wpfvAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString(), credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json().catch( function () { throw new Error( 'Resposta inválida do servidor (HTTP ' + response.status + ').' ); } );
			} )
			.then( function ( response ) {
				if ( ! response.success ) throw new Error( response.data && response.data.message ? response.data.message : 'Falha ao consultar o RD CRM.' );
				if ( response.data && response.data.warning ) rdMessage( response.data.warning, true );
				return response.data.items || [];
			} );
	}
	const rdPipeline = document.getElementById( 'wpfv-rdcrm-pipeline' );
	const rdStage = document.getElementById( 'wpfv-rdcrm-stage' );
	const rdOwner = document.getElementById( 'wpfv-rdcrm-owner' );
	const rdStatus = document.getElementById( 'wpfv-rdcrm-catalog-status' );
	const rdCatalogReady = document.getElementById( 'wpfv-rdcrm-catalog-ready' );
	const rdRefresh = document.getElementById( 'wpfv-rdcrm-refresh-catalogs' );
	if ( rdRefresh ) {
		rdRefresh.addEventListener( 'click', function () {
			if ( ! window.confirm( 'A página será recarregada. Salve as alterações do formulário antes de atualizar os dados do RD CRM. Deseja continuar?' ) ) return;
			rdRefresh.disabled = true;
			if ( rdStatus ) rdStatus.textContent = 'Atualizando listas do RD CRM…';
			const body = new URLSearchParams( { action: 'wpfv_rdcrm_refresh_catalogs', _ajax_nonce: window.wpfvAdmin.nonce } );
			fetch( window.wpfvAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString(), credentials: 'same-origin' } )
				.then( function ( response ) { return response.json(); } )
				.then( function ( response ) {
					if ( ! response.success ) throw new Error( response.data && response.data.message ? response.data.message : 'Não foi possível atualizar as listas.' );
					window.location.reload();
				} )
				.catch( function ( error ) {
					if ( rdStatus ) rdStatus.textContent = error.message;
					rdRefresh.disabled = false;
				} );
		} );
	}
	let rdBaseLoaded = false;
	let rdFieldsLoaded = false;
	let rdHasError = false;
	function updateRdReady() { if ( rdCatalogReady ) rdCatalogReady.value = rdBaseLoaded && rdFieldsLoaded ? '1' : '0'; }
	function rdMessage( message, error ) {
		if ( error ) rdHasError = true;
		if ( ! error && rdHasError ) return;
		if ( rdStatus ) {
			rdStatus.textContent = message;
			rdStatus.style.color = error ? '#b32d2e' : '';
		}
	}
	function fillRdSelect( select, items, placeholder ) {
		const selected = String( select.dataset.selected || select.value || '' );
		select.innerHTML = '';
		select.appendChild( new Option( placeholder, '' ) );
		let found = false;
		items.forEach( function ( item ) {
			const option = new Option( item.label, item.value );
			option.dataset.multiple = item.multiple ? '1' : '0';
			if ( selected && ( String( item.value ) === selected || String( item.legacy_value || '' ) === selected ) ) {
				option.selected = true;
				found = true;
			}
			select.appendChild( option );
		} );
		if ( selected && ! found ) select.appendChild( new Option( 'Salvo (indisponível): ' + selected, selected, true, true ) );
	}
	function loadRdStages() {
		if ( ! rdPipeline.value ) return Promise.resolve();
		rdStage.disabled = true;
		return requestRdCatalog( 'stages', { pipeline_id: rdPipeline.value } ).then( function ( items ) {
			fillRdSelect( rdStage, items, '— Selecione a etapa —' );
		} ).finally( function () { rdStage.disabled = false; } );
	}
	if ( rdPipeline && rdStage && rdOwner ) {
		rdPipeline.addEventListener( 'change', function () {
			rdBaseLoaded = false;
			updateRdReady();
			rdStage.dataset.selected = '';
			rdStage.innerHTML = '';
			rdStage.appendChild( new Option( '— Selecione a etapa —', '' ) );
			loadRdStages().then( function () { rdBaseLoaded = true; updateRdReady(); } ).catch( function ( error ) { rdMessage( error.message + ' Os valores salvos foram preservados.', true ); } );
		} );
		requestRdCatalog( 'pipelines' ).then( function ( items ) {
			fillRdSelect( rdPipeline, items, '— Selecione o funil —' );
			return loadRdStages();
		} ).then( function () { return requestRdCatalog( 'users' ); } ).then( function ( items ) {
			fillRdSelect( rdOwner, items, '— Selecione o responsável —' );
			rdBaseLoaded = true;
			updateRdReady();
			rdMessage( 'Funis, etapas e responsáveis carregados.', false );
		} ).catch( function ( error ) {
			rdMessage( error.message + ' Os valores salvos foram preservados. Consulte Contatos > Logs.', true );
		} );
	const rdFields = {};
	function syncRdFixedRow( row ) {
		const source = row.querySelector( '.wpfv-rd-source' );
		const target = row.querySelector( '.wpfv-rd-target' );
		const controls = row.querySelector( '.wpfv-rd-fixed-controls' );
		const format = row.querySelector( '.wpfv-rd-fixed-format' );
		const fixed = source.value === '__fixed__';
		controls.hidden = ! fixed;
		format.hidden = ! fixed || ! String( target.value || target.dataset.selected || '' ).startsWith( 'custom:' );
	}
	function loadRdFieldRow( entitySelect ) {
		const row = entitySelect.closest( 'tr' );
		const target = row.querySelector( '.wpfv-rd-target' );
			const entity = entitySelect.value;
			target.disabled = true;
			if ( ! rdFields[ entity ] ) {
				rdFields[ entity ] = requestRdCatalog( 'fields', { entity: entity } ).catch( function ( error ) {
					delete rdFields[ entity ];
					throw error;
				} );
			}
			const request = rdFields[ entity ];
		return request.then( function ( items ) {
			fillRdSelect( target, items, '— Selecione o campo —' );
			syncRdFixedRow( row );
			return true;
			} ).catch( function ( error ) {
				rdMessage( error.message + ' Os mapeamentos salvos foram preservados. Consulte Contatos > Logs.', true );
				return false;
			} ).finally( function () { target.disabled = false; } );
		}
	function bindRdRow( entitySelect ) {
		const row = entitySelect.closest( 'tr' );
		const source = row.querySelector( '.wpfv-rd-source' );
		const target = row.querySelector( '.wpfv-rd-target' );
		const fixedList = row.querySelector( '.wpfv-rd-fixed-list' );
		source.addEventListener( 'change', function () { syncRdFixedRow( row ); } );
		target.addEventListener( 'change', function () {
			if ( source.value === '__fixed__' ) fixedList.value = target.selectedOptions[0] && target.selectedOptions[0].dataset.multiple === '1' ? '1' : '0';
			syncRdFixedRow( row );
		} );
		entitySelect.addEventListener( 'change', function () {
			target.dataset.selected = '';
			target.innerHTML = '';
			target.appendChild( new Option( '— Selecione o campo —', '' ) );
			fixedList.value = '0';
			syncRdFixedRow( row );
			loadRdFieldRow( entitySelect );
		} );
		syncRdFixedRow( row );
		return loadRdFieldRow( entitySelect );
		}
		Promise.all( Array.from( document.querySelectorAll( '.wpfv-rd-entity' ) ).map( bindRdRow ) ).then( function ( results ) {
			rdFieldsLoaded = results.every( Boolean );
			updateRdReady();
		} );
		const rdMapping = document.querySelector( '.wpfv-rd-mapping' );
		if ( rdMapping ) {
			const body = rdMapping.querySelector( 'tbody' );
			const template = rdMapping.querySelector( 'template' );
			rdMapping.querySelector( '.wpfv-add-rd-mapping' ).addEventListener( 'click', function () {
				const row = template.content.firstElementChild.cloneNode( true );
				body.appendChild( row );
				bindRdRow( row.querySelector( '.wpfv-rd-entity' ) );
				row.querySelector( '.wpfv-rd-source' ).focus();
			} );
			rdMapping.addEventListener( 'click', function ( event ) {
				const button = event.target.closest( '.wpfv-remove-rd-mapping' );
				if ( button ) {
					button.closest( 'tr' ).remove();
					if ( ! body.children.length ) rdMapping.querySelector( '.wpfv-add-rd-mapping' ).click();
				}
			} );
		}
	}

	const smtpProvider = document.getElementById( 'wpfv-smtp-provider' );
	if ( smtpProvider ) {
		const smtpHost = document.getElementById( 'wpfv-smtp-host' );
		const smtpPort = document.getElementById( 'wpfv-smtp-port' );
		const smtpEncryption = document.getElementById( 'wpfv-smtp-encryption' );
		const smtpHint = document.getElementById( 'wpfv-smtp-hint' );

		smtpProvider.addEventListener( 'change', function () {
			const option = smtpProvider.options[ smtpProvider.selectedIndex ];
			if ( option.dataset.host ) smtpHost.value = option.dataset.host;
			if ( option.dataset.port ) smtpPort.value = option.dataset.port;
			if ( option.dataset.encryption ) smtpEncryption.value = option.dataset.encryption;
			if ( smtpHint ) smtpHint.textContent = option.dataset.hint || '';
		} );

		smtpEncryption.addEventListener( 'change', function () {
			if ( 'ssl' === smtpEncryption.value && '587' === smtpPort.value ) smtpPort.value = '465';
			if ( 'tls' === smtpEncryption.value && '465' === smtpPort.value ) smtpPort.value = '587';
		} );
	}

	document.querySelectorAll( '.wpfv-smtp-test' ).forEach( function ( box ) {
		const button = box.querySelector( '.wpfv-test-smtp' );
		const status = box.querySelector( '.wpfv-smtp-test-status' );
		const hint = box.querySelector( '.wpfv-smtp-test-hint' );
		const details = box.querySelector( '.wpfv-smtp-test-details' );
		const recipient = document.getElementById( 'wpfv-smtp-test-to' );
		const form = box.closest( 'form' );
		if ( ! button || ! status || ! form ) {
			return;
		}

		button.addEventListener( 'click', function () {
			const body = new URLSearchParams();
			body.append( 'action', 'wpfv_test_smtp' );
			body.append( '_ajax_nonce', window.wpfvAdmin.nonce );
			body.append( 'smtp_test_to', recipient ? recipient.value : '' );
			[ 'smtp_provider', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name' ].forEach( function ( name ) {
				const input = form.querySelector( '[name="' + name + '"]' );
				body.append( name, input ? input.value : '' );
			} );
			const auth = form.querySelector( '[name="smtp_auth"]' );
			if ( auth && auth.checked ) body.append( 'smtp_auth', '1' );

			button.disabled = true;
			status.textContent = 'Enviando teste…';
			status.style.color = '';
			if ( hint ) hint.hidden = true;
			if ( details ) details.hidden = true;

			fetch( window.wpfvAdmin.ajaxUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString(),
				credentials: 'same-origin'
			} ).then( function ( response ) {
				return response.json();
			} ).then( function ( response ) {
				const data = response.data || {};
				status.textContent = data.message || ( response.success ? 'E-mail de teste enviado.' : 'Falha ao enviar o teste.' );
				status.style.color = response.success ? '#008a20' : '#b32d2e';
				if ( hint && data.hint ) {
					hint.textContent = data.hint;
					hint.hidden = false;
				}
				if ( details && data.transcript ) {
					details.querySelector( '.wpfv-smtp-test-transcript' ).textContent = data.transcript;
					details.hidden = false;
				}
			} ).catch( function () {
				status.textContent = 'Não foi possível concluir o teste. Tente novamente.';
				status.style.color = '#b32d2e';
			} ).finally( function () {
				button.disabled = false;
			} );
		} );
	} );
}() );

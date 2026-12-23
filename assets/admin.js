( function () {
	'use strict';

	var root = document.querySelector( '.sbsm' );
	if ( ! root ) {
		return;
	}
	var field = function ( name ) {
		return root.querySelector( '[name="' + name + '"]' );
	};

	// Show only the settings of the chosen connection type.
	var choices = root.querySelectorAll( 'input[name="mailer"]' );
	var showPanel = function () {
		var current = root.querySelector( 'input[name="mailer"]:checked' );
		var panelName = current ? current.getAttribute( 'data-panel' ) : '';
		root.querySelectorAll( '[data-sbsm-panel]' ).forEach( function ( panel ) {
			panel.hidden = panel.getAttribute( 'data-sbsm-panel' ) !== panelName;
		} );
		if ( panelName === 'api' ) {
			root.querySelectorAll( '[data-sbsm-region]' ).forEach( function ( box ) {
				box.hidden = box.getAttribute( 'data-sbsm-region' ) !== current.value;
			} );
			root.querySelectorAll( '[data-sbsm-extra]' ).forEach( function ( box ) {
				box.hidden = current.getAttribute( 'data-' + box.getAttribute( 'data-sbsm-extra' ) ) !== '1';
			} );
		}
	};
	choices.forEach( function ( choice ) {
		choice.addEventListener( 'change', showPanel );
	} );
	if ( choices.length ) {
		showPanel();
	}

	// Mark the setting the connection check complained about.
	var invalid = root.querySelector( '[data-sbsm-invalid]' );
	if ( invalid && invalid.getAttribute( 'data-sbsm-invalid' ) ) {
		var wrong = field( invalid.getAttribute( 'data-sbsm-invalid' ) );
		if ( wrong ) {
			wrong.classList.add( 'sbsm-invalid' );
			wrong.setAttribute( 'aria-invalid', 'true' );
		}
	}

	// Autodiscovery: find the server settings from the email address.
	var user = root.querySelector( '[data-sbsm-user]' );
	var detect = root.querySelector( '[data-sbsm-detect]' );
	if ( user && detect && window.sbsmAdmin ) {
		var auto = root.querySelector( '[data-sbsm-auto]' );
		var status = root.querySelector( '[data-sbsm-status]' );
		var last = '';
		var show = function ( text, kind ) {
			status.textContent = text;
			status.className = 'sbsm-callout is-' + kind;
			status.hidden = false;
		};
		var search = function () {
			var email = user.value.trim();
			if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
				return;
			}
			last = email;
			detect.disabled = true;
			show( window.sbsmAdmin.searching, 'warn' );
			var body = new URLSearchParams( { action: 'sbsm_discover', _ajax_nonce: window.sbsmAdmin.nonce, email: email } );
			window.fetch( window.sbsmAdmin.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					detect.disabled = false;
					if ( ! json.success ) {
						show( json.data && json.data.message ? json.data.message : window.sbsmAdmin.error, 'bad' );
						return;
					}
					var found = json.data;
					if ( found.host ) {
						field( 'host' ).value = found.host;
					}
					field( 'port' ).value = found.port;
					field( 'encryption' ).value = found.enc;
					field( 'auth' ).checked = true;
					field( 'provider' ).value = found.provider || '';
					if ( found.user ) {
						user.value = found.user;
						last = found.user;
					}
					var from = field( 'from_email' );
					if ( from && ! from.value ) {
						from.value = email;
					}
					show( found.message, found.verified ? 'good' : 'warn' );
				} )
				.catch( function () {
					detect.disabled = false;
					show( window.sbsmAdmin.error, 'bad' );
				} );
		};
		detect.addEventListener( 'click', search );
		user.addEventListener( 'change', function () {
			if ( auto.checked && user.value.trim() !== last ) {
				search();
			}
		} );
	}

	var all = root.querySelector( '[data-sbsm-all]' );
	if ( all ) {
		all.addEventListener( 'change', function () {
			root.querySelectorAll( 'input[name="ids[]"]' ).forEach( function ( box ) {
				box.checked = all.checked;
			} );
		} );
	}
	var print = root.querySelector( '[data-sbsm-print]' );
	if ( print ) {
		print.addEventListener( 'click', function () {
			window.print();
		} );
	}

	// Fill in the server data of a provider template.
	var provider = root.querySelector( '[data-sbsm-provider]' );
	if ( provider ) {
		var note = root.querySelector( '[data-sbsm-note]' );
		var showNote = function () {
			var text = provider.options[ provider.selectedIndex ].getAttribute( 'data-note' ) || '';
			note.textContent = text;
			note.hidden = ! text;
		};
		provider.addEventListener( 'change', function () {
			var option = provider.options[ provider.selectedIndex ];
			if ( option.value ) {
				field( 'host' ).value = option.getAttribute( 'data-host' );
				field( 'port' ).value = option.getAttribute( 'data-port' );
				field( 'encryption' ).value = option.getAttribute( 'data-enc' );
				field( 'auth' ).checked = true;
				if ( option.getAttribute( 'data-user' ) ) {
					field( 'user' ).value = option.getAttribute( 'data-user' );
				}
			}
			showNote();
		} );
		showNote();
	}

	// Suggest the matching port if a standard port was entered.
	var encryption = root.querySelector( '[data-sbsm-port]' );
	if ( encryption ) {
		encryption.addEventListener( 'change', function () {
			var port = field( 'port' );
			var next = encryption.options[ encryption.selectedIndex ].getAttribute( 'data-port' );
			if ( port && [ '', '25', '465', '587' ].indexOf( port.value ) !== -1 ) {
				port.value = next;
			}
		} );
	}

	// Routing rules: add, remove and reorder rules, groups and conditions.
	var rules = root.querySelector( '.sbsm-rules' );
	if ( rules ) {
		var counter = 1000;
		var copy = function ( kind, placeholder, name ) {
			var template = root.querySelector( '[data-sbsm-template="' + kind + '"]' );
			var box = document.createElement( 'div' );
			box.innerHTML = template.innerHTML.split( placeholder ).join( name );
			return box.firstElementChild;
		};
		root.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( 'button' );
			if ( ! button ) {
				return;
			}
			var rule = button.closest( '[data-sbsm-rule]' );
			var group = button.closest( '[data-sbsm-group]' );
			var kind = button.getAttribute( 'data-sbsm-add' );
			var added = null;
			if ( kind === 'rule' ) {
				added = rules.appendChild( copy( 'rule', '__rule__', counter++ ) );
			} else if ( kind === 'group' ) {
				var groupName = rule.getAttribute( 'data-sbsm-rule' ) + '[groups][' + ( counter++ ) + ']';
				added = rule.querySelector( '.sbsm-groups' ).appendChild( copy( 'group', '__name__', groupName ) );
			} else if ( kind === 'condition' ) {
				var rowName = group.getAttribute( 'data-sbsm-group' ) + '[' + ( counter++ ) + ']';
				added = group.insertBefore( copy( 'condition', '__name__', rowName ), button );
			} else if ( button.hasAttribute( 'data-sbsm-remove' ) ) {
				var row = button.closest( '[data-sbsm-condition]' );
				if ( rule.querySelectorAll( '[data-sbsm-condition]' ).length === 1 ) {
					// A rule keeps one row; it is only emptied.
					row.querySelector( 'input' ).value = '';
				} else if ( group.querySelectorAll( '[data-sbsm-condition]' ).length === 1 ) {
					group.remove();
				} else {
					row.remove();
				}
			} else if ( button.hasAttribute( 'data-sbsm-delete' ) ) {
				rule.remove();
			} else if ( button.getAttribute( 'data-sbsm-move' ) === 'up' && rule.previousElementSibling ) {
				rules.insertBefore( rule, rule.previousElementSibling );
				button.focus();
			} else if ( button.getAttribute( 'data-sbsm-move' ) === 'down' && rule.nextElementSibling ) {
				rules.insertBefore( rule.nextElementSibling, rule );
				button.focus();
			}
			if ( added ) {
				var first = added.querySelector( 'input[type="text"]' );
				if ( first ) {
					first.focus();
				}
			}
		} );
	}

	// Prevent a second submit while the mail server answers.
	root.querySelectorAll( 'form[data-sbsm-busy]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function () {
			var button = form.querySelector( 'button[type="submit"]' );
			button.disabled = true;
			button.textContent = form.getAttribute( 'data-sbsm-busy' );
		} );
	} );
}() );

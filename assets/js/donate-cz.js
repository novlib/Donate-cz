/**
 * Donate CZ frontend: donation form, modal and live progress.
 *
 * No dependencies and no inline configuration: everything comes from data
 * attributes, so the page can be cached and a strict CSP needs no nonce.
 * Initialization is idempotent and also runs for forms inserted later
 * (builder popups, AJAX content): MutationObserver, the "dcz:init" event
 * and window.DonateCZ.init(root).
 *
 * @package DonateCZ
 */
( function () {
	'use strict';

	var UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
	var tokenCache = {};

	function locale() {
		return document.documentElement.lang || 'cs-CZ';
	}

	function formatMoney( halere, currency ) {
		var amount = halere / 100;
		try {
			return new Intl.NumberFormat( locale(), {
				style: 'currency',
				currency: currency || 'CZK',
				minimumFractionDigits: amount % 1 ? 2 : 0,
				maximumFractionDigits: 2,
			} ).format( amount );
		} catch ( e ) {
			return amount + ' Kč';
		}
	}

	function sprintf( text, value ) {
		return String( text ).replace( '%s', value );
	}

	function parseConfig( root ) {
		try {
			return JSON.parse( root.getAttribute( 'data-dcz-config' ) || '{}' );
		} catch ( e ) {
			return {};
		}
	}

	function request( url, options ) {
		options = options || {};
		options.credentials = 'same-origin';
		options.headers = options.headers || {};
		options.headers.Accept = 'application/json';
		return fetch( url, options ).then( function ( response ) {
			return response
				.json()
				.catch( function () {
					return {};
				} )
				.then( function ( body ) {
					return { status: response.status, body: body || {} };
				} );
		} );
	}

	/* Session token: fetched after load, never part of the cached HTML. */
	function getToken( api, force ) {
		var cached = tokenCache[ api ];
		if ( ! force && cached && Date.now() - cached.at < ( cached.ttl - 120 ) * 1000 ) {
			return Promise.resolve( cached );
		}
		var pending = request( api + 'session' ).then( function ( res ) {
			if ( 200 !== res.status || ! res.body.token ) {
				throw new Error( 'session' );
			}
			var entry = {
				token: res.body.token,
				at: Date.now(),
				ttl: res.body.expires_in || 7200,
				minSeconds: res.body.min_seconds || 0,
			};
			tokenCache[ api ] = entry;
			return entry;
		} );
		pending.catch( function () {
			delete tokenCache[ api ];
		} );
		return pending;
	}

	function Form( root ) {
		this.root = root;
		this.form = root.querySelector( 'form.dcz-form' );
		this.api = root.getAttribute( 'data-dcz-api' ) || '';
		this.config = parseConfig( root );
		this.i18n = this.config.i18n || {};
		this.step = 1;
		this.steps = this.form ? this.form.querySelectorAll( '[data-dcz-step]' ) : [];
		this.status = root.querySelector( '[data-dcz-status]' );
		this.busy = false;
		this.startedAt = Date.now();
	}

	Form.prototype.init = function () {
		var self = this;
		this.showResult();
		if ( ! this.form ) {
			return;
		}
		if ( ! this.config.preview ) {
			getToken( this.api ).catch( function () {} );
		}

		this.form.addEventListener( 'click', function ( e ) {
			var t = e.target.closest( 'button' );
			if ( ! t || ! self.form.contains( t ) ) {
				return;
			}
			if ( t.hasAttribute( 'data-dcz-next' ) ) {
				e.preventDefault();
				self.next();
			} else if ( t.hasAttribute( 'data-dcz-back' ) ) {
				e.preventDefault();
				self.go( self.step - 1 );
			}
		} );
		this.form.addEventListener( 'change', function ( e ) {
			var t = e.target;
			if ( 'amount_choice' === t.name ) {
				var custom = self.field( 'amount_custom' );
				if ( custom ) {
					custom.value = '';
				}
			}
			if ( 'frequency' === t.name ) {
				self.applyFrequency();
			}
			if ( t.hasAttribute( 'data-dcz-toggle' ) ) {
				self.toggle( t.getAttribute( 'data-dcz-toggle' ), t.checked );
			}
			if ( t.hasAttribute( 'data-dcz-toggle-select' ) ) {
				self.toggle( t.getAttribute( 'data-dcz-toggle-select' ), '' !== t.value );
			}
			self.clearError( t.name === 'amount_choice' || t.name === 'amount_custom' ? 'amount' : t.name );
			self.updateSummary();
		} );
		this.form.addEventListener( 'input', function ( e ) {
			if ( 'ico' === e.target.name ) {
				self.ares( e.target.value );
			}
			if ( 'amount_custom' === e.target.name ) {
				Array.prototype.forEach.call( self.form.querySelectorAll( '[name="amount_choice"]' ), function ( r ) {
					r.checked = false;
				} );
				self.clearError( 'amount' );
				self.updateSummary();
			}
		} );
		this.form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			self.submit();
		} );
		this.applyFrequency();
		this.updateSummary();
	};

	/* Shows only the payment methods that serve the chosen frequency. */
	Form.prototype.applyFrequency = function () {
		var monthly = 'monthly' === this.frequency();
		var key = monthly ? 'data-dcz-monthly' : 'data-dcz-once';
		var first = null;
		var keep = false;
		Array.prototype.forEach.call( this.form.querySelectorAll( '.dcz-method' ), function ( label ) {
			var input = label.querySelector( 'input' );
			var show = '0' !== label.getAttribute( key );
			var note = label.querySelector( '[data-dcz-reminder]' );
			label.hidden = ! show;
			if ( note ) {
				note.hidden = ! monthly;
			}
			if ( input ) {
				input.disabled = ! show;
				if ( show && ! first ) {
					first = input;
				}
				if ( show && input.checked ) {
					keep = true;
				}
				if ( ! show ) {
					input.checked = false;
				}
			}
		} );
		if ( ! keep && first ) {
			first.checked = true;
		}
	};

	/* ARES: fills the empty company and address fields from a valid IČO. */
	Form.prototype.ares = function ( value ) {
		var self = this;
		var ico = String( value || '' ).replace( /\s+/g, '' );
		if ( ! this.config.ares || this.config.preview || ! /^\d{8}$/.test( ico ) || ico === this.aresDone ) {
			return;
		}
		this.aresDone = ico;
		request( this.api + 'ares/' + ico )
			.then( function ( res ) {
				if ( 200 !== res.status || ! res.body.ok ) {
					return;
				}
				[
					[ 'company', 'name' ],
					[ 'street', 'street' ],
					[ 'city', 'city' ],
					[ 'zip', 'zip' ],
				].forEach( function ( pair ) {
					var input = self.field( pair[ 0 ] );
					var text = res.body[ pair[ 1 ] ];
					if ( input && '' === input.value.trim() && 'string' === typeof text && '' !== text ) {
						input.value = text;
						self.clearError( pair[ 0 ] );
					}
				} );
			} )
			.catch( function () {} );
	};

	Form.prototype.field = function ( name ) {
		return this.form.querySelector( '[name="' + name + '"]' );
	};

	/**
	 * Whether a field is switched off inside its step (address without a
	 * receipt, dedication without a type). A whole step hidden by the
	 * stepper does not count: its fields still belong to the donation.
	 *
	 * @param {Element} el Field.
	 * @return {boolean} Off.
	 */
	Form.prototype.isOff = function ( el ) {
		for ( var node = el; node && node !== this.form; node = node.parentElement ) {
			if ( node.hidden && ! node.hasAttribute( 'data-dcz-step' ) ) {
				return true;
			}
		}
		return false;
	};

	Form.prototype.value = function ( name ) {
		var el = this.form.querySelector( '[name="' + name + '"]:checked' ) || this.field( name );
		if ( ! el ) {
			return '';
		}
		if ( 'checkbox' === el.type ) {
			return el.checked;
		}
		if ( 'radio' === el.type && ! el.checked ) {
			return '';
		}
		return el.value;
	};

	Form.prototype.toggle = function ( id, show ) {
		var group = document.getElementById( id );
		if ( group ) {
			group.hidden = ! show;
		}
	};

	Form.prototype.amount = function () {
		var c = this.config;
		/* A fixed amount, or whole crowns from an own field of the form (F7c). */
		if ( 'fixed' === c.amountType ) {
			return c.fixed;
		}
		if ( 'field' === c.amountType ) {
			var source = this.form.querySelector( '[data-dcz-custom="' + c.field + '"]' );
			var value = source ? String( source.value ).replace( /\s+/g, '' ) : '';
			if ( ! value ) {
				return 0;
			}
			return /^\d{1,10}$/.test( value ) ? parseInt( value, 10 ) * 100 : NaN;
		}
		var custom = String( this.value( 'amount_custom' ) || '' ).replace( /\s+/g, '' );
		if ( custom ) {
			return /^\d{1,10}$/.test( custom ) ? parseInt( custom, 10 ) * 100 : NaN;
		}
		var choice = this.value( 'amount_choice' );
		return choice ? parseInt( choice, 10 ) : 0;
	};

	/* One-time or monthly: tiles, a "monthly" checkbox or a fixed choice. */
	Form.prototype.frequency = function () {
		var checked = this.form.querySelector( '[name="frequency"]:checked' );
		if ( checked ) {
			return checked.value;
		}
		var el = this.field( 'frequency' );
		return el && 'hidden' === el.type ? el.value : 'once';
	};

	Form.prototype.method = function () {
		var id = this.value( 'method' );
		var methods = this.config.methods || [];
		for ( var i = 0; i < methods.length; i++ ) {
			if ( methods[ i ].id === id ) {
				return methods[ i ];
			}
		}
		return null;
	};

	/* Display only: the server recomputes the fee. */
	Form.prototype.fee = function ( amount ) {
		var m = this.method();
		if ( ! m || ! this.value( 'cover_fees' ) || ( ! m.feeBp && ! m.feeFixed ) ) {
			return 0;
		}
		var total = Math.ceil( ( ( amount + m.feeFixed ) * 10000 ) / ( 10000 - m.feeBp ) );
		return total - amount;
	};

	Form.prototype.updateSummary = function () {
		var amount = this.amount();
		var text = '';
		if ( amount > 0 ) {
			text = sprintf( 'monthly' === this.frequency() ? this.i18n.summaryMonth : this.i18n.summaryOnce, formatMoney( amount, this.config.currency ) );
			var fee = this.fee( amount );
			if ( fee > 0 ) {
				text += ' ' + sprintf( this.i18n.summaryFee, formatMoney( amount + fee, this.config.currency ) );
			}
			/* Display only: the server rounds monthly PayPal amounts (and raises a covered fee). */
			var m = this.method();
			var step = m && 'monthly' === this.frequency() ? m.monthlyStep || 0 : 0;
			if ( step > 0 ) {
				var rounded = Math.max( step, Math.floor( ( amount + step / 2 ) / step ) * step );
				var total = fee > 0 ? Math.ceil( ( rounded + fee ) / step ) * step : rounded;
				if ( total !== amount + fee ) {
					text += ' ' + sprintf( this.i18n.summaryRound, formatMoney( total, this.config.currency ) );
				}
			}
		}
		Array.prototype.forEach.call( this.root.querySelectorAll( '[data-dcz-summary]' ), function ( el ) {
			if ( el.textContent !== text ) {
				el.textContent = text;
			}
		} );
	};

	Form.prototype.setError = function ( name, message ) {
		var slot = this.form.querySelector( '[data-dcz-error="' + name + '"]' );
		if ( slot ) {
			slot.textContent = message;
			slot.hidden = false;
		}
		var input = 'amount' === name ? this.field( 'amount_custom' ) || this.form.querySelector( '[name="amount_choice"]' ) : this.field( name );
		if ( input ) {
			input.setAttribute( 'aria-invalid', 'true' );
		}
		return input;
	};

	Form.prototype.clearError = function ( name ) {
		var slot = this.form.querySelector( '[data-dcz-error="' + name + '"]' );
		if ( slot ) {
			slot.textContent = '';
			slot.hidden = true;
		}
		Array.prototype.forEach.call( this.form.querySelectorAll( '[name="' + name + '"][aria-invalid]' ), function ( el ) {
			el.removeAttribute( 'aria-invalid' );
		} );
		if ( 'amount' === name ) {
			Array.prototype.forEach.call( this.form.querySelectorAll( '[name="amount_custom"],[name="amount_choice"]' ), function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
		}
	};

	/*
	 * Client-side checks of one step (the server repeats all of them). The
	 * form is built from blocks (M12 F7): a step is checked by what it
	 * contains. Step 0 (single layout) is the whole form.
	 */
	Form.prototype.validateStep = function ( step ) {
		var errors = {};
		var c = this.config;
		var i18n = this.i18n;
		var self = this;
		var scope = 'single' === c.layout || ! step ? this.form : this.form.querySelector( '[data-dcz-step="' + step + '"]' );
		if ( ! scope ) {
			return errors;
		}
		var has = function ( selector ) {
			return !! scope.querySelector( selector );
		};
		var message = function ( el, fallback ) {
			return ( el && el.getAttribute( 'data-dcz-message' ) ) || fallback;
		};

		var amountHere = has( '[name="amount_choice"],[name="amount_custom"]' ) || ( 'field' === c.amountType && has( '[data-dcz-custom="' + c.field + '"]' ) );
		if ( amountHere ) {
			var amount = this.amount();
			/* An offered amount is always accepted; the limits are for the donor's own. */
			var offered = 'field' !== c.amountType && ! String( this.value( 'amount_custom' ) || '' ).trim() && !! this.value( 'amount_choice' );
			if ( ! amount || isNaN( amount ) ) {
				errors.amount = i18n.amount;
			} else if ( offered ) {
				// Nothing more to check.
			} else if ( amount < c.min ) {
				errors.amount = sprintf( i18n.amountMin, formatMoney( c.min, c.currency ) );
			} else if ( amount > c.max ) {
				errors.amount = sprintf( i18n.amountMax, formatMoney( c.max, c.currency ) );
			}
		}
		Array.prototype.forEach.call( scope.querySelectorAll( 'input[required],textarea[required],select[required]' ), function ( input ) {
			if ( self.isOff( input ) || 'consent' === input.name ) {
				return;
			}
			if ( 'checkbox' === input.type ? ! input.checked : ! String( input.value ).trim() ) {
				errors[ input.name ] = message( input, i18n.required );
			}
		} );
		/* Own fields of the form: type, pattern and range as the browser checks them. */
		Array.prototype.forEach.call( scope.querySelectorAll( '[data-dcz-custom]' ), function ( input ) {
			if ( self.isOff( input ) || errors[ input.name ] || 'checkbox' === input.type || ! String( input.value ).trim() ) {
				return;
			}
			if ( input.validity && ! input.validity.valid ) {
				errors[ input.name ] = message( input, i18n.invalid );
			}
		} );
		if ( has( '[name="email"]' ) ) {
			var email = String( this.value( 'email' ) ).trim();
			if ( email && ! /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test( email ) ) {
				errors.email = message( this.field( 'email' ), i18n.email );
			}
		}
		var zip = scope.querySelector( '[name="zip"]' );
		if ( zip && ! this.isOff( zip ) && zip.value && ! /^\d{5}$/.test( zip.value.replace( /\s+/g, '' ) ) ) {
			errors.zip = i18n.zip;
		}
		if ( has( '[name="method"]' ) ) {
			var method = this.method();
			if ( ! method ) {
				errors.method = i18n.method;
			} else if ( 'card' === method.id && this.amount() < c.cardMin ) {
				errors.amount = sprintf( i18n.cardMin, formatMoney( c.cardMin, c.currency ) );
			}
		}
		if ( has( '[name="consent"]' ) && ! this.value( 'consent' ) ) {
			errors.consent = message( this.field( 'consent' ), i18n.consent );
		}

		Object.keys( errors ).forEach( function ( name ) {
			self.setError( name, errors[ name ] );
		} );
		return errors;
	};

	Form.prototype.focusFirstError = function ( errors ) {
		var names = Object.keys( errors );
		if ( ! names.length ) {
			return;
		}
		if ( 'stepper' === this.config.layout ) {
			var target = this.stepOf( names[ 0 ] );
			if ( target && target !== this.step ) {
				this.go( target, true );
			}
		}
		var input = 'amount' === names[ 0 ] ? this.field( 'amount_custom' ) || this.form.querySelector( '[name="amount_choice"]' ) : this.field( names[ 0 ] );
		if ( input && 'function' === typeof input.focus ) {
			input.focus();
		}
	};

	/* The step a field is in (the form decides where each block goes). */
	Form.prototype.stepOf = function ( name ) {
		var el = 'amount' === name ? this.field( 'amount_custom' ) || this.form.querySelector( '[name="amount_choice"]' ) : this.field( name );
		var step = el && el.closest ? el.closest( '[data-dcz-step]' ) : null;
		return step ? parseInt( step.getAttribute( 'data-dcz-step' ), 10 ) : 1;
	};

	Form.prototype.next = function () {
		var errors = this.validateStep( this.step );
		if ( Object.keys( errors ).length ) {
			this.focusFirstError( errors );
			return;
		}
		this.go( this.step + 1 );
	};

	Form.prototype.go = function ( step, keepFocus ) {
		if ( step < 1 || step > this.steps.length ) {
			return;
		}
		this.step = step;
		Array.prototype.forEach.call( this.steps, function ( el ) {
			el.hidden = parseInt( el.getAttribute( 'data-dcz-step' ), 10 ) !== step;
		} );
		Array.prototype.forEach.call( this.root.querySelectorAll( '[data-dcz-step-indicator]' ), function ( el ) {
			if ( parseInt( el.getAttribute( 'data-dcz-step-indicator' ), 10 ) === step ) {
				el.setAttribute( 'aria-current', 'step' );
			} else {
				el.removeAttribute( 'aria-current' );
			}
		} );
		if ( ! keepFocus ) {
			var legend = this.form.querySelector( '[data-dcz-step="' + step + '"] .dcz-step__title' );
			if ( legend ) {
				legend.setAttribute( 'tabindex', '-1' );
				legend.focus();
			}
		}
	};

	Form.prototype.payload = function ( token ) {
		var self = this;
		var data = {
			token: token,
			captcha: this.captchaToken || '',
			website: this.value( 'website' ),
			campaign: this.config.campaign,
			frequency: this.frequency(),
			amount: this.amount(),
			method: this.value( 'method' ),
			cover_fees: !! this.value( 'cover_fees' ),
			consent: !! this.value( 'consent' ),
			marketing: !! this.value( 'marketing' ),
			tax_receipt: !! this.value( 'tax_receipt' ),
			anonymous: !! this.value( 'anonymous' ),
			source_page: this.config.sourcePage || 0,
			locale: this.config.locale || '',
			redirect: this.config.redirect || '',
			utm: {},
		};
		[ 'first_name', 'last_name', 'email', 'phone', 'street', 'city', 'zip', 'company', 'ico', 'birth_date', 'message', 'dedication_type', 'dedication_name' ].forEach( function ( name ) {
			var el = self.field( name );
			if ( el && ! self.isOff( el ) ) {
				data[ name ] = String( el.value ).trim();
			}
		} );
		/* Own fields of the form, by key. */
		data.fields = {};
		Array.prototype.forEach.call( this.form.querySelectorAll( '[data-dcz-custom]' ), function ( el ) {
			if ( ! self.isOff( el ) ) {
				data.fields[ el.getAttribute( 'data-dcz-custom' ) ] = 'checkbox' === el.type ? el.checked : String( el.value ).trim();
			}
		} );
		try {
			var params = new URLSearchParams( window.location.search );
			[ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ].forEach( function ( key ) {
				if ( params.get( key ) ) {
					data.utm[ key ] = params.get( key ).slice( 0, 100 );
				}
			} );
		} catch ( e ) {}
		return data;
	};

	Form.prototype.say = function ( message, isError ) {
		if ( this.status ) {
			this.status.textContent = message || '';
			this.status.classList.toggle( 'dcz-status--error', !! isError );
		}
	};

	Form.prototype.setBusy = function ( busy ) {
		this.busy = busy;
		this.root.classList.toggle( 'dcz-is-busy', busy );
		var submit = this.form.querySelector( '[data-dcz-submit]' );
		if ( submit ) {
			submit.disabled = busy || !! this.config.preview;
			submit.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
		}
	};

	Form.prototype.submit = function () {
		var self = this;
		if ( this.busy ) {
			return;
		}
		if ( this.config.preview ) {
			this.say( this.i18n.preview, true );
			return;
		}
		var errors = {};
		var steps = [ 0 ];
		steps.forEach( function ( step ) {
			var e = self.validateStep( step );
			Object.keys( e ).forEach( function ( k ) {
				errors[ k ] = e[ k ];
			} );
		} );
		if ( Object.keys( errors ).length ) {
			this.say( this.i18n.fixErrors, true );
			this.focusFirstError( errors );
			return;
		}

		this.setBusy( true );
		this.say( this.i18n.sending, false );
		this.send( false );
	};

	Form.prototype.send = function ( retried ) {
		var self = this;
		getToken( this.api, retried )
			.then( function ( entry ) {
				// Respect the minimum fill time instead of failing.
				var wait = entry.minSeconds * 1000 - ( Date.now() - entry.at ) + 250;
				return new Promise( function ( resolve ) {
					setTimeout( resolve, Math.max( 0, wait ) );
				} ).then( function () {
					return request( self.api + 'donations', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify( self.payload( entry.token ) ),
					} );
				} );
			} )
			.then( function ( res ) {
				var body = res.body;
				if ( 200 === res.status && body.ok ) {
					return self.handleSuccess( body );
				}
				if ( 403 === res.status && 'session_expired' === body.code && ! retried ) {
					return self.send( true );
				}
				self.captchaToken = '';
				self.setBusy( false );
				if ( 403 === res.status && 'captcha_required' === body.code && body.captcha ) {
					self.captcha( body.captcha );
				}
				if ( 422 === res.status && body.fields ) {
					Object.keys( body.fields ).forEach( function ( name ) {
						self.setError( name, body.fields[ name ] );
					} );
					self.focusFirstError( body.fields );
				}
				self.say( body.message || self.i18n.generic, true );
			} )
			.catch( function () {
				self.setBusy( false );
				self.say( self.i18n.network, true );
			} );
	};

	/*
	 * Turnstile check, only after the server reported suspicious activity
	 * (spec 23.2). The script is loaded from Cloudflare at that moment, never
	 * on a normal page view. A solved check resubmits the form.
	 */
	var turnstileLoading = null;
	var TURNSTILE_SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

	function loadTurnstile( src ) {
		if ( window.turnstile ) {
			return Promise.resolve( window.turnstile );
		}
		if ( src !== TURNSTILE_SCRIPT ) {
			return Promise.reject( new Error( 'script' ) );
		}
		if ( ! turnstileLoading ) {
			turnstileLoading = new Promise( function ( resolve, reject ) {
				var script = document.createElement( 'script' );
				script.src = TURNSTILE_SCRIPT;
				script.async = true;
				script.onload = function () {
					if ( window.turnstile ) {
						resolve( window.turnstile );
					} else {
						reject( new Error( 'script' ) );
					}
				};
				script.onerror = function () {
					turnstileLoading = null;
					reject( new Error( 'script' ) );
				};
				document.head.appendChild( script );
			} );
		}
		return turnstileLoading;
	}

	Form.prototype.captcha = function ( info ) {
		var self = this;
		if ( ! info.sitekey || ! /^[A-Za-z0-9_-]{1,100}$/.test( info.sitekey ) ) {
			return;
		}
		if ( ! this.captchaBox ) {
			this.captchaBox = document.createElement( 'div' );
			this.captchaBox.className = 'dcz-captcha';
			( this.status && this.status.parentNode ? this.status.parentNode : this.root ).insertBefore( this.captchaBox, this.status || null );
		}
		loadTurnstile( info.script ).then(
			function ( turnstile ) {
				if ( undefined !== self.captchaWidget ) {
					turnstile.reset( self.captchaWidget );
					return;
				}
				self.captchaWidget = turnstile.render( self.captchaBox, {
					sitekey: info.sitekey,
					callback: function ( value ) {
						self.captchaToken = String( value || '' );
						self.setBusy( true );
						self.say( self.i18n.sending, false );
						self.send( false );
					},
					'expired-callback': function () {
						self.captchaToken = '';
					},
				} );
			},
			function () {
				self.say( self.i18n.network, true );
			}
		);
	};

	Form.prototype.handleSuccess = function ( body ) {
		if ( 'redirect' === body.action && /^https?:\/\//i.test( body.redirect || '' ) ) {
			this.say( this.i18n.redirecting, false );
			window.location.assign( body.redirect );
			return;
		}
		if ( 'transfer' === body.action && body.data && body.data.variable_symbol ) {
			this.showTransfer( body.data );
			return;
		}
		this.setBusy( false );
		this.say( this.i18n.generic, true );
	};

	/*
	 * Bank transfer details. Everything is set as text; the QR code is the
	 * server's SVG shown as an image, so it cannot run scripts.
	 */
	function transferBox( data, i18n ) {
		var box = document.createElement( 'div' );
		var heading = document.createElement( 'h3' );
		var intro = document.createElement( 'p' );
		var list = document.createElement( 'dl' );
		box.className = 'dcz-transfer';
		box.setAttribute( 'tabindex', '-1' );
		heading.textContent = i18n.transferTitle || '';
		intro.textContent = data.standing_order ? i18n.transferStanding || '' : i18n.transferIntro || '';
		box.appendChild( heading );
		box.appendChild( intro );
		[
			[ i18n.transferAccount, data.account ],
			[ 'IBAN', data.iban ],
			[ i18n.transferBank, data.bank ],
			[ i18n.transferSymbol, data.variable_symbol ],
			[ i18n.transferAmount, data.amount ],
			[ i18n.transferMessage, data.message ],
		].forEach( function ( row ) {
			if ( ! row[ 1 ] ) {
				return;
			}
			var dt = document.createElement( 'dt' );
			var dd = document.createElement( 'dd' );
			dt.textContent = row[ 0 ] || '';
			dd.textContent = String( row[ 1 ] );
			list.appendChild( dt );
			list.appendChild( dd );
		} );
		box.appendChild( list );
		if ( 'string' === typeof data.qr_svg && 0 === data.qr_svg.indexOf( '<svg ' ) ) {
			var img = document.createElement( 'img' );
			img.className = 'dcz-transfer__qr';
			img.alt = i18n.transferQr || '';
			img.width = 200;
			img.height = 200;
			img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent( data.qr_svg );
			box.appendChild( img );
		}
		var note = document.createElement( 'p' );
		note.textContent = i18n.transferEmail || '';
		box.appendChild( note );
		return box;
	}

	Form.prototype.showTransfer = function ( data ) {
		var box = transferBox( data, this.i18n );
		this.form.hidden = true;
		this.form.parentNode.insertBefore( box, this.form.nextSibling );
		this.say( '', false );
		box.focus();
	};

	/* After returning from the gateway: ?dcz_donation=<uuid>. */
	Form.prototype.showResult = function () {
		var panel = this.root.querySelector( '[data-dcz-result]' );
		var id;
		try {
			id = new URLSearchParams( window.location.search ).get( 'dcz_donation' );
		} catch ( e ) {
			id = null;
		}
		if ( ! panel || ! id || ! UUID.test( id ) || document.querySelector( '[data-dcz-result-owner]' ) ) {
			return;
		}
		panel.setAttribute( 'data-dcz-result-owner', '1' );
		var self = this;
		var attempts = 0;
		panel.hidden = false;
		panel.textContent = this.i18n.checking;

		( function poll() {
			request( self.api + 'donations/' + id + '/status' )
				.then( function ( res ) {
					if ( 200 !== res.status ) {
						panel.hidden = true;
						return;
					}
					panel.className = 'dcz-result dcz-result--' + res.body.status;
					panel.textContent = res.body.message || '';
					if ( 'pending' === res.body.status && attempts++ < 5 ) {
						setTimeout( poll, 3000 );
					} else {
						panel.focus();
					}
				} )
				.catch( function () {
					panel.hidden = true;
				} );
		} )();
	};

	/* Live progress bars. */
	function initProgress( el ) {
		var url = el.getAttribute( 'data-dcz-progress-live' );
		if ( ! url ) {
			return;
		}
		request( url ).then( function ( res ) {
			if ( 200 !== res.status ) {
				return;
			}
			var d = res.body;
			var percent = Math.max( 0, Math.min( 100, parseInt( d.percent, 10 ) || 0 ) );
			el.style.setProperty( '--dcz-progress', percent + '%' );
			var track = el.querySelector( '[role="progressbar"]' );
			if ( track ) {
				track.setAttribute( 'aria-valuenow', String( percent ) );
			}
			var set = function ( key, text ) {
				var node = el.querySelector( '[data-dcz-p="' + key + '"]' );
				if ( node ) {
					node.textContent = text;
				}
			};
			set( 'raised', d.raised_formatted );
			set( 'percent', percent + ' %' );
			set( 'donors', String( d.donors ) );
			if ( null !== d.days_left && undefined !== d.days_left ) {
				set( 'days', String( d.days_left ) );
			}
		} );
	}

	/*
	 * [donate_thankyou]: the result of ?dcz_donation=<uuid>. The status
	 * endpoint returns no personal data; everything is set as text.
	 */
	function initThankyou( el ) {
		var id;
		try {
			id = new URLSearchParams( window.location.search ).get( 'dcz_donation' );
		} catch ( e ) {
			id = null;
		}
		if ( ! id || ! UUID.test( id ) || document.querySelector( '[data-dcz-result-owner]' ) ) {
			return;
		}
		el.setAttribute( 'data-dcz-result-owner', '1' );
		var config = parseConfig( el );
		var i18n = config.i18n || {};
		var api = el.getAttribute( 'data-dcz-api' ) || '';
		var attempts = 0;
		var status = document.createElement( 'p' );
		status.className = 'dcz-result';
		status.setAttribute( 'role', 'status' );
		status.textContent = i18n.checking || '';
		el.textContent = '';
		el.appendChild( status );

		function render( body ) {
			el.textContent = '';
			status.className = 'dcz-result dcz-result--' + body.status;
			status.textContent = body.message || '';
			el.appendChild( status );
			var list = document.createElement( 'dl' );
			list.className = 'dcz-thankyou__summary';
			[
				[ i18n.amount, body.amount ],
				[ i18n.campaign, body.campaign ],
				[ i18n.frequency, body.monthly ? i18n.monthly : i18n.once ],
			].forEach( function ( row ) {
				if ( ! row[ 1 ] ) {
					return;
				}
				var dt = document.createElement( 'dt' );
				var dd = document.createElement( 'dd' );
				dt.textContent = row[ 0 ] || '';
				dd.textContent = String( row[ 1 ] );
				list.appendChild( dt );
				list.appendChild( dd );
			} );
			if ( 'failed' !== body.status ) {
				el.appendChild( list );
			}
			if ( body.transfer && body.transfer.variable_symbol ) {
				el.appendChild( transferBox( body.transfer, i18n ) );
			}
			if ( 'paid' === body.status && body.receipt ) {
				var receipt = document.createElement( 'p' );
				receipt.textContent = i18n.receipt || '';
				el.appendChild( receipt );
			}
			if ( 'paid' === body.status && /^https?:\/\//i.test( config.portal || '' ) ) {
				var p = document.createElement( 'p' );
				var a = document.createElement( 'a' );
				a.href = config.portal;
				a.textContent = i18n.portal || '';
				p.appendChild( a );
				el.appendChild( p );
			}
		}

		( function poll() {
			request( api + 'donations/' + id + '/status' )
				.then( function ( res ) {
					if ( 200 !== res.status ) {
						status.textContent = i18n.notFound || '';
						return;
					}
					render( res.body );
					if ( 'pending' === res.body.status && ! res.body.transfer && attempts++ < 5 ) {
						setTimeout( poll, 3000 );
					} else {
						el.focus();
					}
				} )
				.catch( function () {
					status.textContent = i18n.notFound || '';
				} );
		} )();
	}

	/* [donate_share]: Web Share API when available, copy link. */
	function initShare( el ) {
		var url = el.getAttribute( 'data-dcz-url' ) || '';
		var native = el.querySelector( '[data-dcz-share-native]' );
		if ( native && navigator.share ) {
			native.hidden = false;
		}
		el.addEventListener( 'click', function ( e ) {
			var button = e.target.closest && e.target.closest( 'button' );
			if ( ! button || ! /^https?:\/\//i.test( url ) ) {
				return;
			}
			if ( button.hasAttribute( 'data-dcz-share-native' ) && navigator.share ) {
				navigator.share( { url: url, title: el.getAttribute( 'data-dcz-title' ) || document.title } ).catch( function () {} );
			} else if ( button.hasAttribute( 'data-dcz-copy' ) ) {
				var done = function () {
					var status = el.querySelector( '.dcz-share__status' );
					if ( status ) {
						status.textContent = button.getAttribute( 'data-dcz-copied' ) || '';
					}
				};
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( url ).then( done ).catch( function () {} );
				} else {
					window.prompt( '', url );
				}
			}
		} );
	}

	/* Modal: native <dialog> gives the focus trap and Esc; we restore focus and lock scroll. */
	var lastTrigger = null;

	function openModal( id, trigger ) {
		var dialog = document.getElementById( id );
		if ( ! dialog || 'function' !== typeof dialog.showModal ) {
			return;
		}
		lastTrigger = trigger;
		init( dialog );
		document.documentElement.classList.add( 'dcz-scroll-lock' );
		dialog.showModal();
		var first = dialog.querySelector( 'input:not([type="hidden"]):not([tabindex="-1"]), button:not([data-dcz-close])' );
		if ( first ) {
			first.focus();
		}
	}

	function onDialogClose( dialog ) {
		document.documentElement.classList.remove( 'dcz-scroll-lock' );
		if ( lastTrigger && document.contains( lastTrigger ) ) {
			lastTrigger.focus();
		}
		lastTrigger = null;
		void dialog;
	}

	document.addEventListener( 'click', function ( e ) {
		var opener = e.target.closest && e.target.closest( '[data-dcz-open]' );
		if ( opener ) {
			e.preventDefault();
			openModal( opener.getAttribute( 'data-dcz-open' ), opener );
			return;
		}
		var closer = e.target.closest && e.target.closest( '[data-dcz-close]' );
		if ( closer ) {
			var dialog = closer.closest( 'dialog' );
			if ( dialog ) {
				dialog.close();
			}
			return;
		}
		// Click on the backdrop closes the dialog.
		if ( e.target.matches && e.target.matches( 'dialog.dcz-modal' ) ) {
			e.target.close();
		}
	} );
	document.addEventListener(
		'close',
		function ( e ) {
			if ( e.target.matches && e.target.matches( 'dialog.dcz-modal' ) ) {
				onDialogClose( e.target );
			}
		},
		true
	);

	function init( root ) {
		root = root && root.querySelectorAll ? root : document;
		// The thank-you block owns the payment result, so it runs before the forms.
		Array.prototype.forEach.call( root.querySelectorAll( '[data-dcz-thankyou]:not([data-dcz-ready])' ), function ( el ) {
			el.setAttribute( 'data-dcz-ready', '' );
			initThankyou( el );
		} );
		Array.prototype.forEach.call( root.querySelectorAll( '[data-dcz-share]:not([data-dcz-ready])' ), function ( el ) {
			el.setAttribute( 'data-dcz-ready', '' );
			initShare( el );
		} );
		var forms = [];
		if ( root.matches && root.matches( '[data-dcz-form]' ) ) {
			forms.push( root );
		}
		Array.prototype.push.apply( forms, root.querySelectorAll( '[data-dcz-form]' ) );
		forms.forEach( function ( el ) {
			if ( el.hasAttribute( 'data-dcz-ready' ) ) {
				return;
			}
			el.setAttribute( 'data-dcz-ready', '' );
			new Form( el ).init();
		} );
		Array.prototype.forEach.call( root.querySelectorAll( '[data-dcz-progress-live]:not([data-dcz-ready])' ), function ( el ) {
			el.setAttribute( 'data-dcz-ready', '' );
			initProgress( el );
		} );
	}

	window.DonateCZ = window.DonateCZ || {};
	window.DonateCZ.init = init;

	document.addEventListener( 'dcz:init', function ( e ) {
		init( e.target === document ? document : e.target );
	} );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			init( document );
		} );
	} else {
		init( document );
	}

	if ( 'MutationObserver' in window ) {
		var scheduled = false;
		new MutationObserver( function ( mutations ) {
			if ( scheduled ) {
				return;
			}
			for ( var i = 0; i < mutations.length; i++ ) {
				if ( mutations[ i ].addedNodes.length ) {
					scheduled = true;
					setTimeout( function () {
						scheduled = false;
						init( document );
					}, 50 );
					return;
				}
			}
		} ).observe( document.documentElement, { childList: true, subtree: true } );
	}
} )();

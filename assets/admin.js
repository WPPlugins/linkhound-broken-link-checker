/* global LinkHound */
( function () {
	'use strict';

	const t = LinkHound.i18n;
	const progressEl = document.getElementById( 'linkhound-progress' );
	const scanBtn = document.getElementById( 'linkhound-scan' );

	function post( action, data ) {
		const body = new URLSearchParams( Object.assign( { action: 'linkhound_' + action, nonce: LinkHound.nonce }, data || {} ) );
		return fetch( LinkHound.ajax, { method: 'POST', credentials: 'same-origin', body } )
			.then( ( r ) => r.json() )
			.then( ( json ) => {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data ) || 'error' );
				}
				return json.data;
			} );
	}

	const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

	// "Scan now" - keep asking the server to do a small batch until nothing is left.
	async function scan() {
		scanBtn.disabled = true;
		progressEl.textContent = t.scanning;
		let first = true;
		try {
			for ( let i = 0; i < 500; i++ ) {
				const p = await post( 'scan', first ? { restart: 1 } : {} );
				first = false;
				if ( p.skipped === 'load' || p.skipped === 'locked' ) {
					progressEl.textContent = t.busy;
					await sleep( 5000 );
					continue;
				}
				progressEl.textContent = p.parsing ? t.parsing : t.checking.replace( '%d', p.due );
				if ( ! p.parsing && p.due === 0 ) {
					break;
				}
			}
			progressEl.textContent = t.done;
			window.location.reload();
		} catch ( e ) {
			progressEl.textContent = t.error;
		} finally {
			scanBtn.disabled = false;
		}
	}

	if ( scanBtn ) {
		scanBtn.addEventListener( 'click', scan );
	}

	// Bulk actions: the same requests as the row links, one link at a time.
	document.addEventListener( 'submit', async ( e ) => {
		const form = e.target;
		const select = form.querySelector( '#bulk-action-selector-top' );
		if ( ! select ) {
			return;
		}
		const submitter = e.submitter;
		let act = select.value;
		if ( submitter && submitter.id === 'doaction2' ) {
			act = form.querySelector( '#bulk-action-selector-bottom' ).value;
		} else if ( submitter && submitter.id !== 'doaction' ) {
			return; // The search box or something else: let it submit.
		}
		if ( ! act || act === '-1' ) {
			return;
		}
		e.preventDefault();
		const boxes = Array.from( form.querySelectorAll( 'input.lh-cb:checked' ) );
		if ( ! boxes.length ) {
			return;
		}
		if ( act === 'unlink' && ! window.confirm( t.confirmUnlinkMany.replace( '%d', boxes.length ) ) ) {
			return;
		}
		form.classList.add( 'lh-busy' );
		let failed = 0;
		for ( const box of boxes ) {
			const row = box.closest( 'tr' );
			row.classList.add( 'lh-working' );
			try {
				await post( act, { id: box.value } );
				if ( act !== 'recheck' ) {
					row.classList.add( 'lh-done' );
					setTimeout( () => row.remove(), 400 );
				}
			} catch ( err ) {
				failed++;
			} finally {
				row.classList.remove( 'lh-working' );
			}
		}
		form.classList.remove( 'lh-busy' );
		if ( failed ) {
			window.alert( t.error );
		}
		if ( act === 'recheck' || failed ) {
			window.location.reload();
		}
	} );

	// Edit / unlink / recheck / ignore links in the table.
	document.addEventListener( 'click', async ( e ) => {
		const a = e.target.closest( '.lh-act' );
		if ( ! a ) {
			return;
		}
		e.preventDefault();
		const act = a.dataset.act;
		const id = a.dataset.id;
		const row = a.closest( 'tr' );
		const data = { id };

		if ( act === 'edit' ) {
			const url = window.prompt( t.newUrl, a.dataset.url || '' );
			if ( ! url ) {
				return;
			}
			data.url = url;
		}
		if ( act === 'unlink' && ! window.confirm( t.confirmUnlink ) ) {
			return;
		}

		row.classList.add( 'lh-working' );
		try {
			await post( act, data );
			if ( act === 'recheck' ) {
				window.location.reload();
				return;
			}
			row.classList.add( 'lh-done' );
			setTimeout( () => row.remove(), 400 );
		} catch ( err ) {
			window.alert( t.error );
		} finally {
			row.classList.remove( 'lh-working' );
		}
	} );
} )();

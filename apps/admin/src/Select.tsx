/**
 * Ported from Flareo AI 1.1 (D16) for the API Providers page and the Connection card (plan §21). Native <select> stays on
 * Sigma's other screens. It looks like our text inputs;
 * past 8 options (or when a typed value is allowed) a search field sits on top of the open list. It filters label
 * and id anywhere, ignoring case and accents, and highlights the match. Model lists group by vendor and show the id
 * and context. Windowed past 100 rows (OpenRouter lists hundreds). WAI-ARIA: the trigger is a button that opens a
 * listbox; the search field is a combobox over it (aria-activedescendant), with the result count in a live region.
 * ≤ 600 px the list is a bottom sheet with the field's name and Close. DSGN design/select/select-spec.md; SMM 18 §7.
 * No dependency.
 */
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Icon } from './ui';

export interface SelectOption {
	value: string;
	label: string;
	/** A model's id, shown muted under the label (and searched). */
	id?: string;
	/** Context size, price… shown at the right. */
	meta?: string;
	/** Vendor or other heading; options without one go under "Other" when any option has one. */
	group?: string;
	/** A sub-row, indented under the option before it (Context → Abilities: one plugin under Other plugins). */
	sub?: boolean;
	disabled?: boolean;
	/** A decorative mark before the label (the Add provider list). */
	icon?: ReactNode;
}

interface Props {
	id: string;
	value: string;
	options: SelectOption[];
	onChange: ( value: string ) => void;
	/** The field's name, for the search field ("Search {label}") and the list. A <label htmlFor={ id }> still labels the trigger. */
	label: string;
	/** When there is no visible <label htmlFor>. */
	ariaLabel?: string;
	describedBy?: string;
	invalid?: boolean;
	disabled?: boolean;
	placeholder?: string;
	/** "Search models…" for model lists. */
	searchPlaceholder?: string;
	/** OpenAI-compatible model ids: the last row offers the typed text. */
	allowCustom?: boolean;
	width?: 'wide' | 'narrow';
	className?: string;
}

const SEARCH_FROM = 8;
const WINDOW_FROM = 100;
/** Fixed row heights (DSGN), so windowing can compute offsets: one line, with the id line, group header; then the sheet's (touch). */
const ROWS = { row: 36, tall: 48, head: 28 };
const SHEET_ROWS = { row: 44, tall: 56, head: 32 };
const VIEW = 320;
const SHEET = '(max-width: 600px)';

/** Lowercased, accents off: "Café" → "cafe". */
const fold = ( s: string ) => s.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();

/** The text with the first folded match of q marked. */
function mark( text: string, q: string ): ReactNode {
	if ( ! q ) return text;
	// Fold char by char so the match maps back to the original text (accents drop out, lengths stay per char).
	const map: number[] = [];
	let folded = '';
	for ( let i = 0; i < text.length; i++ ) {
		const f = fold( text[ i ] );
		for ( let k = 0; k < f.length; k++ ) map.push( i );
		folded += f;
	}
	const at = folded.indexOf( q );
	if ( at < 0 ) return text;
	const start = map[ at ];
	const end = ( map[ at + q.length - 1 ] ?? text.length - 1 ) + 1;
	return (
		<>
			{ text.slice( 0, start ) }
			<mark className="select__match">{ text.slice( start, end ) }</mark>
			{ text.slice( end ) }
		</>
	);
}

/** "128K context", "1M context": rounded down (SMM). */
export function contextNote( tokens?: number ): string {
	if ( ! tokens ) return '';
	return tokens >= 1e6
		? /* translators: %s: millions of tokens. */ sprintf( __( '%sM context', 'sigma' ), String( Math.floor( tokens / 1e5 ) / 10 ) )
		: /* translators: %s: thousands of tokens. */ sprintf( __( '%sK context', 'sigma' ), String( Math.floor( tokens / 1e3 ) ) );
}

type Row = { kind: 'head'; label: string } | { kind: 'opt'; opt: SelectOption; i: number } | { kind: 'custom'; value: string };

export function Select( { id, value, options: given, onChange, label, ariaLabel, describedBy, invalid, disabled, placeholder, searchPlaceholder, allowCustom, width, className = '' }: Props ) {
	const uid = useId();
	const listId = `${ uid }-list`;
	const [ open, setOpen ] = useState( false );
	const [ query, setQuery ] = useState( '' );
	const [ active, setActive ] = useState( -1 );
	const [ up, setUp ] = useState( false );
	const [ top, setTop ] = useState( 0 );
	const [ sheet, setSheet ] = useState( false );
	const [ said, setSaid ] = useState( '' );
	const trigger = useRef< HTMLButtonElement >( null );
	const box = useRef< HTMLDivElement >( null );
	const list = useRef< HTMLDivElement >( null );
	const search = useRef< HTMLInputElement >( null );
	const typed = useRef( { text: '', at: 0 } );
	// A saved id that isn't listed (compatible providers) shows under "Other", chosen, so it can be seen and changed.
	const options = useMemo(
		() => ( allowCustom && value && ! given.some( ( o ) => o.value === value ) ? [ ...given, { value, label: value, id: value, group: given.some( ( o ) => o.group ) ? __( 'Other', 'sigma' ) : undefined } ] : given ),
		[ given, value, allowCustom ]
	);
	const searchable = options.length > SEARCH_FROM || !! allowCustom;
	const H = sheet ? SHEET_ROWS : ROWS;
	const tall = options.some( ( o ) => o.id || o.meta );

	const keys = useMemo( () => options.map( ( o ) => fold( `${ o.label } ${ o.id ?? '' } ${ o.value }` ) ), [ options ] );
	const q = fold( query.trim() );
	const custom = allowCustom && query.trim() && ! options.some( ( o ) => o.value === query.trim() ) ? query.trim() : '';
	// The rows: group heads (when any option has a group), the matching options, then the typed value.
	const rows = useMemo( () => {
		const hits = options.map( ( opt, i ) => ( { opt, i } ) ).filter( ( { i } ) => ! q || keys[ i ].includes( q ) );
		const out: Row[] = [];
		if ( options.some( ( o ) => o.group ) ) {
			const groups = new Map< string, typeof hits >();
			const other = __( 'Other', 'sigma' );
			for ( const h of hits ) {
				const g = h.opt.group || other;
				groups.set( g, [ ...( groups.get( g ) ?? [] ), h ] );
			}
			for ( const [ g, items ] of groups ) {
				out.push( { kind: 'head', label: g } );
				for ( const h of items ) out.push( { kind: 'opt', ...h } );
			}
		} else {
			for ( const h of hits ) out.push( { kind: 'opt', ...h } );
		}
		if ( custom ) out.push( { kind: 'custom', value: custom } );
		return out;
	}, [ options, keys, q, custom ] );
	const picks = useMemo( () => rows.map( ( r, k ) => ( r.kind === 'head' || ( r.kind === 'opt' && r.opt.disabled ) ? -1 : k ) ).filter( ( k ) => k >= 0 ), [ rows ] );
	const hitCount = rows.filter( ( r ) => r.kind === 'opt' ).length;
	// Each option's place among the options (heads skipped), for aria-posinset/setsize: windowed lists render only some.
	const pos = useMemo( () => {
		let n = 0;
		return rows.map( ( r ) => ( r.kind === 'head' ? 0 : ++n ) );
	}, [ rows ] );
	const setSize = pos.length ? Math.max( ...pos ) : 0;

	// Row offsets, for windowing and scrolling the active row into view.
	const height = ( r: Row ) => ( r.kind === 'head' ? H.head : tall && r.kind === 'opt' ? H.tall : H.row );
	const offsets = useMemo( () => {
		const o = [ 0 ];
		for ( const r of rows ) o.push( o[ o.length - 1 ] + height( r ) );
		return o;
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ rows, tall, sheet ] );
	const total = offsets[ offsets.length - 1 ];
	const windowed = rows.length > WINDOW_FROM;
	let first = 0;
	let last = rows.length;
	if ( windowed ) {
		while ( first < rows.length && offsets[ first + 1 ] < top - VIEW ) first++;
		last = first;
		while ( last < rows.length && offsets[ last ] < top + VIEW * 2 ) last++;
	}

	const selectedRow = rows.findIndex( ( r ) => r.kind === 'opt' && r.opt.value === value );
	const show = ( k: number ) => {
		const el = list.current;
		if ( ! el || k < 0 ) return;
		if ( offsets[ k ] < el.scrollTop ) el.scrollTop = offsets[ k ] - ( k > 0 && rows[ k - 1 ].kind === 'head' ? H.head : 0 );
		else if ( offsets[ k + 1 ] > el.scrollTop + el.clientHeight ) el.scrollTop = offsets[ k + 1 ] - el.clientHeight;
		setTop( el.scrollTop );
	};
	// The name is the field's label and the chosen value ("Font System font"), like a native select.
	const valueId = `${ uid }-value`;
	const [ nameId, setNameId ] = useState< string >();
	useLayoutEffect( () => {
		const l = document.querySelector( `label[for="${ CSS.escape( id ) }"]` );
		if ( l && ! l.id ) l.id = `${ id }-label`;
		setNameId( l ? l.id : ariaLabel ? id : undefined );
	}, [ id, ariaLabel ] );
	const fromEnd = useRef( false );
	/** Opens it; `seed` starts the search with a typed key, `atEnd` opens on the last row (↑). */
	const openList = ( seed = '', atEnd = false ) => {
		if ( disabled ) return;
		const r = trigger.current?.getBoundingClientRect();
		// Flip above when there's less than 240 px below (DSGN) and more room above.
		setUp( !! r && window.innerHeight - r.bottom < 240 && r.top > window.innerHeight - r.bottom );
		setSheet( window.matchMedia?.( SHEET ).matches ?? false );
		fromEnd.current = atEnd;
		setQuery( seed );
		setOpen( true );
	};
	const close = ( focus = true ) => {
		setOpen( false );
		setQuery( '' );
		if ( focus ) trigger.current?.focus();
	};
	const choose = ( r: Row | undefined ) => {
		if ( ! r || r.kind === 'head' || ( r.kind === 'opt' && r.opt.disabled ) ) return;
		onChange( r.kind === 'custom' ? r.value : r.opt.value );
		close();
	};

	// On open: focus the search field (or the list) and show the chosen row.
	useLayoutEffect( () => {
		if ( ! open ) return;
		const k = ( query ? picks[ 0 ] : fromEnd.current ? picks[ picks.length - 1 ] : selectedRow >= 0 ? selectedRow : picks[ 0 ] ) ?? -1;
		setActive( k );
		( searchable ? search.current : list.current )?.focus();
		show( k );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );
	// The sheet locks the page behind it.
	useEffect( () => {
		if ( ! open || ! sheet ) return;
		const was = document.body.style.overflow;
		document.body.style.overflow = 'hidden';
		return () => {
			document.body.style.overflow = was;
		};
	}, [ open, sheet ] );
	// A new search starts at the first match.
	useEffect( () => {
		if ( ! open ) return;
		setActive( picks[ 0 ] ?? -1 );
		if ( list.current ) list.current.scrollTop = 0;
		setTop( 0 );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ q ] );
	// A click outside closes it, focus stays where the click went.
	useEffect( () => {
		if ( ! open ) return;
		const away = ( e: MouseEvent ) => ! box.current?.contains( e.target as Node ) && close( false );
		document.addEventListener( 'mousedown', away );
		return () => document.removeEventListener( 'mousedown', away );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const move = ( to: number ) => {
		if ( ! picks.length ) return;
		const k = picks[ Math.max( 0, Math.min( picks.length - 1, to ) ) ];
		setActive( k );
		show( k );
	};
	const onListKey = ( e: KeyboardEvent ) => {
		const at = picks.indexOf( active );
		const page = 10; // DSGN: PageUp/PageDown move 10
		const step: Record< string, () => void > = {
			ArrowDown: () => move( at + 1 ),
			ArrowUp: () => move( at - 1 ),
			PageDown: () => move( at + page ),
			PageUp: () => move( at - page ),
			Enter: () => choose( rows[ active ] ),
			Escape: () => close(),
			Tab: () => close( false ),
			// In the search field, Home/End move the caret.
			...( searchable ? {} : { Home: () => move( 0 ), End: () => move( picks.length - 1 ), ' ': () => choose( rows[ active ] ) } ),
		};
		const fn = step[ e.key ];
		if ( ! fn ) return;
		if ( e.key !== 'Tab' ) e.preventDefault();
		fn();
	};
	// Closed: arrows, Enter, Space open it; letters pick the next option starting with them, like a native select.
	const onTriggerKey = ( e: KeyboardEvent ) => {
		if ( [ 'ArrowDown', 'ArrowUp', 'Enter', ' ' ].includes( e.key ) ) {
			e.preventDefault();
			openList( '', e.key === 'ArrowUp' && ! e.altKey );
			return;
		}
		if ( e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey ) return;
		// With a search field, a typed key opens it and starts the search.
		if ( searchable ) {
			e.preventDefault();
			openList( e.key );
			return;
		}
		const now = Date.now();
		typed.current = { text: ( now - typed.current.at < 600 ? typed.current.text : '' ) + fold( e.key ), at: now };
		const from = options.findIndex( ( o ) => o.value === value );
		const order = [ ...options.slice( from + 1 ), ...options.slice( 0, from + 1 ) ];
		const hit = order.find( ( o ) => ! o.disabled && fold( o.label ).startsWith( typed.current.text ) ) ?? options.find( ( o ) => ! o.disabled && fold( o.label ).startsWith( typed.current.text ) );
		if ( hit && hit.value !== value ) onChange( hit.value );
	};

	const current = options.find( ( o ) => o.value === value );
	const shown = current?.label ?? ( value || placeholder || __( 'Choose an option', 'sigma' ) );
	// Not "Bulk actions Bulk actions": the value is left out when it only repeats the name.
	const labelledBy = nameId && ( shown === ( ariaLabel ?? label ) ? nameId : `${ nameId } ${ valueId }` );
	const shownId = current?.id && current.id !== current.label ? current.id : '';
	const optId = ( k: number ) => `${ uid }-o${ k }`;
	const count = hitCount
		? /* translators: %s: number of results. */ sprintf( _n( '%s result', '%s results', hitCount, 'sigma' ), String( hitCount ) )
		: __( 'No matches', 'sigma' );
	// The live count speaks after a 300 ms typing pause.
	useEffect( () => {
		const t = window.setTimeout( () => setSaid( query ? count : '' ), 300 );
		return () => window.clearTimeout( t );
	}, [ query, count ] );

	return (
		<div ref={ box } className={ `select${ width ? ` select--${ width }` : '' }${ open ? ' is-open' : '' } ${ className }`.trim() }>
			<button
				ref={ trigger }
				id={ id }
				type="button"
				className="select__trigger"
				aria-haspopup="listbox"
				aria-expanded={ open }
				aria-controls={ open ? listId : undefined }
				aria-label={ ariaLabel }
				aria-labelledby={ labelledBy || undefined }
				aria-describedby={ describedBy }
				aria-invalid={ invalid || undefined }
				disabled={ disabled }
				data-value={ value }
				onClick={ () => ( open ? close() : openList() ) }
				onKeyDown={ onTriggerKey }
			>
				<span id={ valueId } className={ `select__value${ current || value ? '' : ' is-placeholder' }` } title={ current ? [ current.label, shownId ].filter( Boolean ).join( ' ' ) : undefined }>
					{ shown }
					{ shownId && <span className="select__id">{ shownId }</span> }
				</span>
				<span className="select__chevron" aria-hidden="true" />
			</button>
			{ open && (
				<>
					<div className="select__scrim" aria-hidden="true" onMouseDown={ () => close() } />
					<div className={ `select__popover${ up ? ' select__popover--up' : '' }${ sheet ? ' select__popover--sheet' : '' }` }>
						{ sheet && (
							<div className="select__sheet-head">
								<span className="select__sheet-title">{ label }</span>
								<button className="drawer__close" type="button" aria-label={ __( 'Close', 'sigma' ) } onClick={ () => close() }>
									<Icon name="x" size="md" />
								</button>
							</div>
						) }
						{ searchable && (
							<div className="select__search-row">
								<input
									ref={ search }
									className="select__search"
									type="text"
									role="combobox"
									autoComplete="off"
									spellCheck={ false }
									aria-autocomplete="list"
									aria-expanded="true"
									aria-controls={ listId }
									aria-activedescendant={ active >= 0 ? optId( active ) : undefined }
									/* translators: %s: the field's name, e.g. "Model". */
									aria-label={ sprintf( __( 'Search %s', 'sigma' ), label ) }
									placeholder={ searchPlaceholder ?? __( 'Search…', 'sigma' ) }
									value={ query }
									onChange={ ( e ) => setQuery( e.target.value ) }
									onKeyDown={ onListKey }
								/>
								<span className="screen-reader-text" role="status" aria-live="polite">
									{ said }
								</span>
							</div>
						) }
						<div
							ref={ list }
							id={ listId }
							className="select__list"
							role="listbox"
							aria-label={ label }
							tabIndex={ searchable ? -1 : 0 }
							aria-activedescendant={ ! searchable && active >= 0 ? optId( active ) : undefined }
							onKeyDown={ searchable ? undefined : onListKey }
							onScroll={ ( e ) => windowed && setTop( ( e.target as HTMLDivElement ).scrollTop ) }
						>
							<div style={ windowed ? { height: total, position: 'relative' } : undefined }>
								{ windowed && <div style={ { height: offsets[ first ] } } aria-hidden="true" /> }
								{ rows.slice( first, last ).map( ( r, n ) => {
									const k = first + n;
									if ( r.kind === 'head' ) {
										return (
											<div key={ `h${ r.label }` } className="select__group" role="presentation">
												{ r.label }
											</div>
										);
									}
									const sel = r.kind === 'opt' && r.opt.value === value;
									return (
										<div
											key={ r.kind === 'opt' ? `o${ r.i }` : 'custom' }
											id={ optId( k ) }
											role="option"
											data-value={ r.kind === 'custom' ? r.value : r.opt.value }
											className={ `select__option${ r.kind === 'custom' ? ' select__custom' : '' }${ k === active ? ' is-active' : '' }${ tall ? ' select__option--tall' : '' }${ r.kind === 'opt' && r.opt.sub ? ' select__option--sub' : '' }` }
											aria-selected={ sel }
											aria-setsize={ setSize }
											aria-posinset={ pos[ k ] }
											aria-disabled={ r.kind === 'opt' && r.opt.disabled ? true : undefined }
											/* translators: %s: a model id the user typed. */
											aria-label={ r.kind === 'custom' ? sprintf( __( 'Use model ID “%s”', 'sigma' ), r.value ) : undefined }
											onMouseDown={ ( e ) => e.preventDefault() }
											onMouseMove={ () => k !== active && picks.includes( k ) && setActive( k ) }
											onClick={ () => choose( r ) }
										>
											{ r.kind === 'custom' ? (
												<span className="select__label">{ /* translators: %s: a model id the user typed. */ sprintf( __( 'Use “%s”', 'sigma' ), r.value ) }</span>
											) : (
												<>
													{ r.opt.icon }
													<span className="select__text">
														<span className="select__label">{ mark( r.opt.label, q ) }</span>
														{ r.opt.id && r.opt.id !== r.opt.label && <span className="select__id">{ mark( r.opt.id, q ) }</span> }
													</span>
													{ r.opt.meta && <span className="select__meta">{ r.opt.meta }</span> }
												</>
											) }
										</div>
									);
								} ) }
							</div>
							{ ! hitCount && ! custom && (
								<div className="select__empty" role="presentation">
									{ __( 'No matches', 'sigma' ) }
								</div>
							) }
						</div>
					</div>
				</>
			) }
		</div>
	);
}

/** Model options: label, id, "128K context · $1/$4", grouped by vendor for "vendor/model" ids (OpenRouter). */
export function modelOptions( models: { id: string; label?: string; context?: number; note?: string }[] ): SelectOption[] {
	const grouped = models.filter( ( m ) => m.id.includes( '/' ) ).length > models.length / 2;
	return models.map( ( m ) => ( {
		value: m.id,
		label: m.label || m.id,
		id: m.id,
		meta: [ contextNote( m.context ), m.note ?? '' ].filter( Boolean ).join( ' · ' ),
		group: grouped && m.id.includes( '/' ) ? m.id.split( '/' )[ 0 ] : undefined,
	} ) );
}

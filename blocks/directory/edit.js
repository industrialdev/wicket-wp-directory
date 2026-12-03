/**
 * Editor UI for the Wicket Directory block: the settings sidebar and the
 * canvas (a placeholder until a directory is picked, then the server preview).
 */
import { __, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Disabled,
	Notice,
	PanelBody,
	Placeholder,
	RangeControl,
	SelectControl,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { useEntityRecords } from '@wordpress/core-data';
import { decodeEntities } from '@wordpress/html-entities';
import ServerSideRender from '@wordpress/server-side-render';

const POST_TYPE = 'wicket_directory';

// Same limits as BlockAttributes on the server.
const MIN_RESULTS = 1;
const MAX_RESULTS = 50;

// A group directory's Default View (DirectoryConfig::VIEWS).
const VIEW_GROUPS = 'groups';
const VIEW_MEMBERS = 'members';
const VIEW_GROUPS_MEMBERS = 'groups_members';

/**
 * Sort options per directory type, printed by DirectoryBlock::editor_data()
 * from DirectoryType::sort_options(), so the tokens and labels match the
 * server. The first option is the type's default.
 *
 * @type {Object<string, Array<{value: string, label: string}>>}
 */
const SORT_OPTIONS = window.wicketDirectoryEditor?.sortOptions ?? {};

/**
 * Published directories, by title.
 *
 * `context: 'view'` because the default `edit` context needs manage_options
 * for this post type, and editors who place the block aren't admins. The
 * directory type and a group directory's Default View come from the
 * `directory_type` and `directory_view` REST fields, since the config meta is
 * edit-context only.
 *
 * @return {{directories: Array<{id: number, title: string, type: string, view: ?string}>, isResolving: boolean, hasError: boolean}} Directories and the request state.
 */
function usePublishedDirectories() {
	const { records, isResolving, status } = useEntityRecords(
		'postType',
		POST_TYPE,
		{
			status: 'publish',
			per_page: -1,
			orderby: 'title',
			order: 'asc',
			context: 'view',
			_fields: [ 'id', 'title', 'directory_type', 'directory_view' ],
		}
	);

	const directories = ( records ?? [] ).map( ( record ) => ( {
		id: record.id,
		title:
			decodeEntities( record.title?.rendered ?? '' ) ||
			sprintf(
				/* translators: %d: Directory post ID. */
				__( 'Directory #%d', 'wicket-directory' ),
				record.id
			),
		type: record.directory_type,
		view: record.directory_view ?? null,
	} ) );

	const hasError = status === 'ERROR';

	return {
		directories,
		// `records` is null before the first request starts, too.
		isResolving: isResolving || ( records === null && ! hasError ),
		hasError,
	};
}

/**
 * The directory picker, shared by the sidebar and the placeholder.
 *
 * A saved directory that is no longer published stays selected, under an
 * "unavailable" option, so the block keeps pointing at it until the editor
 * picks another one.
 *
 * @param {Object}   props
 * @param {Array}    props.directories   Published directories.
 * @param {number}   props.directoryId   Selected directory ID (0 = none).
 * @param {boolean}  props.isUnavailable Whether the selected ID isn't published.
 * @param {Function} props.onChange      Gets the new directory ID.
 */
function DirectorySelect( {
	directories,
	directoryId,
	isUnavailable,
	onChange,
} ) {
	const options = [
		{ value: '0', label: __( 'Select a directory', 'wicket-directory' ) },
		...directories.map( ( directory ) => ( {
			value: String( directory.id ),
			label: directory.title,
		} ) ),
	];

	if ( isUnavailable ) {
		options.push( {
			value: String( directoryId ),
			label: sprintf(
				/* translators: %d: Directory post ID. */
				__( 'Unavailable directory (ID %d)', 'wicket-directory' ),
				directoryId
			),
			disabled: true,
		} );
	}

	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Select a Directory', 'wicket-directory' ) }
			value={ String( directoryId ) }
			options={ options }
			onChange={ ( value ) => onChange( parseInt( value, 10 ) || 0 ) }
		/>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const {
		directoryId,
		defaultSort,
		resultsPerPage,
		hideKeyword,
		hideLocation,
		hideFilters,
		hideOrderBy,
		collapseRefineOnMobile,
		rosterResultsPerPage,
		collapseRosterRefineOnMobile,
		rosterDefaultSort,
		hideRosterBackLink,
		hideGroupDescription,
		hideRosterKeyword,
		hideRosterLocation,
		hideRosterFilters,
		hideRosterOrderBy,
	} = attributes;

	const blockProps = useBlockProps();
	const { directories, isResolving, hasError } = usePublishedDirectories();

	const selected = directories.find(
		( directory ) => directory.id === directoryId
	);
	const isUnavailable =
		directoryId > 0 && ! isResolving && ! hasError && ! selected;

	// A group directory shows its group list, one group's members, or both.
	const isGroup = selected?.type === 'group';
	const view = isGroup ? selected.view ?? VIEW_GROUPS_MEMBERS : null;
	// The Group Members view has no list: the panel's list options don't apply.
	const showsList = view !== VIEW_MEMBERS;
	const showsMembers = isGroup && view !== VIEW_GROUPS;
	const separateMembers = isGroup && view === VIEW_GROUPS_MEMBERS;

	// An unknown or other-type defaultSort shows (and renders as) the type's default.
	const sortOptions = SORT_OPTIONS[ selected?.type ] ?? [];
	const sortValue = sortOptions.some(
		( option ) => option.value === defaultSort
	)
		? defaultSort
		: sortOptions[ 0 ]?.value;

	// Members are people. Without a sort of its own the member list uses the
	// block's sort when it's an individual one, else the first (BlockAttributes::roster_sort()).
	const rosterSortOptions = SORT_OPTIONS.individual ?? [];
	const rosterSortToken = rosterDefaultSort || defaultSort;
	const rosterSortValue = rosterSortOptions.some(
		( option ) => option.value === rosterSortToken
	)
		? rosterSortToken
		: rosterSortOptions[ 0 ]?.value;

	// Groups have no location search (DirectoryType::has_location()); their members do.
	const hasLocation = ! isGroup;

	// Sort tokens are per type, so a new directory starts on its type's default.
	const selectDirectory = ( id ) =>
		setAttributes( {
			directoryId: id,
			defaultSort: '',
			rosterDefaultSort: '',
		} );

	// RangeControl gives undefined when its number field is cleared.
	const setResultsPerPage = ( value ) => {
		const number = parseInt( value, 10 );

		if ( ! Number.isNaN( number ) ) {
			setAttributes( {
				resultsPerPage: Math.min(
					MAX_RESULTS,
					Math.max( MIN_RESULTS, number )
				),
			} );
		}
	};

	// Reset (undefined) goes back to 0: the member list uses resultsPerPage.
	const setRosterResultsPerPage = ( value ) => {
		const number = parseInt( value, 10 );

		setAttributes( {
			rosterResultsPerPage: Number.isNaN( number )
				? 0
				: Math.min( MAX_RESULTS, Math.max( MIN_RESULTS, number ) ),
		} );
	};

	const picker = isResolving ? (
		<Spinner />
	) : (
		<DirectorySelect
			directories={ directories }
			directoryId={ directoryId }
			isUnavailable={ isUnavailable }
			onChange={ selectDirectory }
		/>
	);

	const notices = (
		<>
			{ hasError && (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'The directories could not be loaded. Reload the editor to try again.',
						'wicket-directory'
					) }
				</Notice>
			) }
			{ isUnavailable && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The selected directory is no longer published, so visitors don’t see it. Publish it again or select another directory.',
						'wicket-directory'
					) }
				</Notice>
			) }
		</>
	);

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Directory', 'wicket-directory' ) }>
					{ notices }
					{ picker }
					{ showsList && sortOptions.length > 0 && (
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __(
								'Default Sort Order',
								'wicket-directory'
							) }
							value={ sortValue }
							options={ sortOptions }
							onChange={ ( value ) =>
								setAttributes( { defaultSort: value } )
							}
						/>
					) }
					{ showsList && (
						<>
							<RangeControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __(
									'Number of Results to Display',
									'wicket-directory'
								) }
								min={ MIN_RESULTS }
								max={ MAX_RESULTS }
								step={ 1 }
								value={ resultsPerPage }
								onChange={ setResultsPerPage }
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Hide Keyword Search',
									'wicket-directory'
								) }
								checked={ hideKeyword }
								onChange={ ( value ) =>
									setAttributes( { hideKeyword: value } )
								}
							/>
							{ hasLocation && (
								<ToggleControl
									__nextHasNoMarginBottom
									label={ __(
										'Hide Location Search',
										'wicket-directory'
									) }
									checked={ hideLocation }
									onChange={ ( value ) =>
										setAttributes( { hideLocation: value } )
									}
								/>
							) }
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Hide Filters',
									'wicket-directory'
								) }
								checked={ hideFilters }
								onChange={ ( value ) =>
									setAttributes( { hideFilters: value } )
								}
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Hide Order By',
									'wicket-directory'
								) }
								checked={ hideOrderBy }
								onChange={ ( value ) =>
									setAttributes( { hideOrderBy: value } )
								}
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Collapse Refine Results by default on mobile/tablet',
									'wicket-directory'
								) }
								checked={ collapseRefineOnMobile }
								disabled={ hideFilters }
								onChange={ ( value ) =>
									setAttributes( {
										collapseRefineOnMobile: value,
									} )
								}
							/>
						</>
					) }
				</PanelBody>
				{ showsMembers && (
					<PanelBody
						title={ __( 'Group Member List', 'wicket-directory' ) }
					>
						{ separateMembers && (
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Hide “Back to Directory” Link',
									'wicket-directory'
								) }
								help={ __(
									'Leads back to the group list. Only shown when the directory’s Default view is “Group List + Member List”.',
									'wicket-directory'
								) }
								checked={ hideRosterBackLink }
								onChange={ ( value ) =>
									setAttributes( {
										hideRosterBackLink: value,
									} )
								}
							/>
						) }
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Hide Group Description',
								'wicket-directory'
							) }
							help={ __(
								'Only shown when the group has a description set.',
								'wicket-directory'
							) }
							checked={ hideGroupDescription }
							onChange={ ( value ) =>
								setAttributes( { hideGroupDescription: value } )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Hide Keyword Search',
								'wicket-directory'
							) }
							checked={ hideRosterKeyword }
							onChange={ ( value ) =>
								setAttributes( { hideRosterKeyword: value } )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Hide Location Search',
								'wicket-directory'
							) }
							checked={ hideRosterLocation }
							onChange={ ( value ) =>
								setAttributes( { hideRosterLocation: value } )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Hide Filters', 'wicket-directory' ) }
							help={ __(
								'Only shown when the Group Member Card has filters set (Filters tab).',
								'wicket-directory'
							) }
							checked={ hideRosterFilters }
							onChange={ ( value ) =>
								setAttributes( { hideRosterFilters: value } )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Hide Order By', 'wicket-directory' ) }
							checked={ hideRosterOrderBy }
							onChange={ ( value ) =>
								setAttributes( { hideRosterOrderBy: value } )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Collapse Refine Results by default on mobile/tablet',
								'wicket-directory'
							) }
							checked={ collapseRosterRefineOnMobile }
							disabled={ hideRosterFilters }
							onChange={ ( value ) =>
								setAttributes( {
									collapseRosterRefineOnMobile: value,
								} )
							}
						/>
						<RangeControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __(
								'Number of Results to Display',
								'wicket-directory'
							) }
							help={
								separateMembers
									? __(
											'Members shown per page of one group’s member list. Reset to use the group list’s number.',
											'wicket-directory'
									  )
									: __(
											'Members shown per page before pagination starts.',
											'wicket-directory'
									  )
							}
							min={ MIN_RESULTS }
							max={ MAX_RESULTS }
							step={ 1 }
							value={ rosterResultsPerPage || resultsPerPage }
							allowReset={ separateMembers }
							onChange={ setRosterResultsPerPage }
						/>
						{ rosterSortOptions.length > 0 && (
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __(
									'Default Sort Order',
									'wicket-directory'
								) }
								value={ rosterSortValue }
								options={ rosterSortOptions }
								onChange={ ( value ) =>
									setAttributes( {
										rosterDefaultSort: value,
									} )
								}
							/>
						) }
					</PanelBody>
				) }
			</InspectorControls>

			<div { ...blockProps }>
				{ directoryId > 0 ? (
					// Disabled keeps the preview's links and form from leaving the editor.
					<Disabled>
						<ServerSideRender
							block="wicket/directory"
							attributes={ attributes }
							skipBlockSupportAttributes
						/>
					</Disabled>
				) : (
					<Placeholder
						icon="groups"
						label={ __( 'Wicket Directory', 'wicket-directory' ) }
						instructions={
							! isResolving && ! hasError && ! directories.length
								? __(
										'There are no published directories yet. An administrator can add one under Directories.',
										'wicket-directory'
								  )
								: __(
										'Select a directory to display. Only published directories are listed.',
										'wicket-directory'
								  )
						}
					>
						{ notices }
						{ ( isResolving || directories.length > 0 ) && picker }
					</Placeholder>
				) }
			</div>
		</>
	);
}

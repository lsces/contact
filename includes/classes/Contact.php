<?php
/**
 * Contact content class — person or business contact stored in liberty_content.
 *
 * Both store their name directly in lc.title — organisation name for a business,
 * plain "Surname, Prefix Forename" sort/display form for a person (see
 * ContactPerson, whose individual prefix/forename/surname/suffix parts live
 * separately as JSON on a dedicated NAME xref item, and whose load() further
 * normalises mInfo['title'] to the fuller "Prefix Forename Surname Suffix" form).
 *
 * @package contact
 */
namespace Bitweaver\Contact;

use Bitweaver\BitBase;
use Bitweaver\BitDate;
use Bitweaver\Liberty\LibertyContent;		// Contact base class

define( 'CONTACT_CONTENT_TYPE_GUID', 'contact' );
defined( 'CONTACTPERSON_CONTENT_TYPE_GUID' )   || define( 'CONTACTPERSON_CONTENT_TYPE_GUID',   'contactperson' );
defined( 'CONTACTBUSINESS_CONTENT_TYPE_GUID' ) || define( 'CONTACTBUSINESS_CONTENT_TYPE_GUID', 'contactbusiness' );
// CONTACTWIKIINDIVIDUAL_CONTENT_TYPE_GUID/CONTACTWIKIGROUP_CONTENT_TYPE_GUID live in contactwiki's
// own bit_setup_inc.php - base contact has no business knowing those guids exist. See
// getAllContentTypeGuids() below for how list_contacts.php still finds them generically.

class Contact extends LibertyContent {

	/** A contact's xref rows (addresses, numbers, links) are date-bounded - see LibertyContent::xrefShowsDates(). */
	public function xrefShowsDates(): bool {
		return true;
	}

	/**
	 * Adds, for an item that links to a contact person, where its picker looks people up (read by
	 * liberty's link picker template). Everything else is left to the base implementation.
	 */
	public function enrichXrefDisplay( array &$pXrefInfo ): void {
		parent::enrichXrefDisplay( $pXrefInfo );
		if( ( $pXrefInfo['template'] ?? '' ) === 'person' ) {
			$pXrefInfo['lookup'] = [
				'url'    => CONTACT_PKG_URL.'includes/lookup_contact.php',
				'params' => [ 'type' => 'contactperson' ],
				'label'  => 'Person',
				'help'   => 'Existing contact person to link to this record.',
			];
		}
	}

	public $mParentId;
	public $mDate;
	public $mTypes;

	protected $mXrefTypeKey = 'contact_types';

	/**
	 * @param int|null $pContactId  Unused legacy param — pass null.
	 * @param int|null $pContentId  liberty_content.content_id to load.
	 */
	public function __construct( $pContactId = NULL, $pContentId = NULL ) {
		parent::__construct();
		$this->registerContentType( CONTACT_CONTENT_TYPE_GUID, [
				'content_type_guid' => CONTACT_CONTENT_TYPE_GUID,
				'content_name' => 'Contact Entry',
				'handler_class' => 'Contact',
				'handler_package' => 'contact',
				'handler_file' => 'Contact.php',
				'maintainer_url' => 'http://lsces.co.uk',
			] );
		$this->mContentId = (int)$pContentId;
		$this->mContentTypeGuid = CONTACT_CONTENT_TYPE_GUID;

		// Date object to handle date and time display
		$this->mDate = new BitDate();

		// Permission setup
		$this->mViewContentPerm  = 'p_contact_view';
		$this->mCreateContentPerm  = 'p_contact_create';
		$this->mUpdateContentPerm  = 'p_contact_update';
		$this->mExpungeContentPerm  = 'p_contact_expunge';
		$this->mAdminContentPerm = 'p_contact_admin';

		$this->mTypes = new ContactType();
	}

	/**
	 * @return bool TRUE when mContentId refers to a real liberty_content row of this
	 *              object's own content type (Contact/ContactPerson/ContactBusiness all
	 *              correctly distinguished via mContentTypeGuid) — not just an id that
	 *              looks syntactically valid.
	 */
	public function isValid() {
		if( !BitBase::verifyId( $this->mContentId ) ) {
			return false;
		}
		return (bool)$this->mDb->getOne(
			"SELECT 1 FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ? AND `content_type_guid` = ?",
			[ $this->mContentId, $this->mContentTypeGuid ]
		);
	}

	/** Load this content item's type-tag markers (P01/P02/B01–B04) into mInfo. */
	public function loadXrefTypeList(): void {
		if ( !$this->isValid() || !empty( $this->mInfo[$this->mXrefTypeKey] ) ) return;
		$this->mInfo[$this->mXrefTypeKey] = $this->xrefType()->getContentTypeMarkers( $this->mContentId );
	}

	/**
	 * Return all available type-tag options for this contact's edit form.
	 *
	 * @return array[]  Each element: ['item' => string, 'name' => string]
	 */
	public function getAvailableTypeItems(): array {
		return $this->xrefType()->getTypeMarkers();
	}

	/**
	 * Which of getAvailableTypeItems()'s own codes are actually set on this contact (e.g. WPxx role
	 * tags ticked for a ContactWikiIndividual) - type markers are deliberately excluded from
	 * mXrefInfo (see LibertyXrefType's own docblock on getTypeMarkerXrefs()), so a display page
	 * wanting "which roles does this contact actually have" needs this rather than scanning
	 * mXrefInfo like every other xref group.
	 *
	 * @return string[]  item codes only, e.g. ['WP01','WP04']
	 */
	public function getSetTypeItems(): array {
		return array_keys( $this->xrefType()->getTypeMarkerXrefs( $this->mContentId ) );
	}

	/**
	 * Load contact record, name parts, and xref groups into $this->mInfo.
	 *
	 * @param int|null   $pContentId    Override mContentId for this load.
	 * @param array|null $pPluginParams Passed through to LibertyContent::load().
	 */
	public function load( $pContentId = NULL, $pPluginParams = NULL ) {
		if ( $pContentId ) $this->mContentId = (int)$pContentId;
		if( $this->verifyId( $this->mContentId ) ) {
			$query = "select con.*, lc.*,
				uue.`login` AS modifier_user, uue.`real_name` AS modifier_real_name,
				uuc.`login` AS creator_user, uuc.`real_name` AS creator_real_name,
				uu.`login` AS linked_user_login, uu.`real_name` AS linked_user_name
				FROM `".BIT_DB_PREFIX."contact` con
				INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.content_id = con.content_id
				LEFT JOIN `".BIT_DB_PREFIX."users_users` uue ON (uue.`user_id` = lc.`modifier_user_id`)
				LEFT JOIN `".BIT_DB_PREFIX."users_users` uuc ON (uuc.`user_id` = lc.`user_id`)
				LEFT JOIN `".BIT_DB_PREFIX."users_users` uu ON uu.`user_id` = con.`role_id`
				WHERE con.`content_id`=?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			if ( $result && $result->numRows() ) {
				$this->mInfo = $result->fields;
				$this->mContentId = (int)$result->fields['content_id'];
				$this->mContactName = $result->fields['title'];
				$this->mInfo['creator'] = $result->fields['creator_real_name'] ?? $result->fields['creator_user'];
				$this->mInfo['editor'] = $result->fields['modifier_real_name'] ?? $result->fields['modifier_user'];
				$this->mInfo['display_url'] = $this->getDisplayUrl();
				$this->mInfo['organisation'] = trim( $this->mInfo['title'] ?? '' );

				$this->loadXrefInfo();

				if ( $imgXref = $this->mXrefInfo->findRowByItem( 'IMG' ) ) {
					$this->mInfo['client_gallery'] = $imgXref['xkey'];
				}
				// Wiki-only item ('music_gallery', defined by a site-local contact xref scheme) -
				// findRowByItem() just returns null for a plain, non-wiki contact, same as any other
				// item this content type never registered, so this is safe to read unconditionally.
				if ( $galleryXref = $this->mXrefInfo->findRowByItem( 'music_gallery' ) ) {
					$this->mInfo['music_gallery'] = $galleryXref['xref'];
				}
				if ( $addressXref = $this->findAddressXref() ) {
					$this->mInfo['house'] = $addressXref['xkey_ext'];
					$this->mInfo['postcode'] = $addressXref['xkey'];
				}
				if ( $linkedXref = $this->mXrefInfo->findRowByItem( '#L' ) ) {
					$this->mInfo['x_coordinate'] = $linkedXref['xkey'];
					$this->mInfo['y_coordinate'] = $linkedXref['xkey_ext'];
				}

				$this->loadXrefTypeList();
			}
		}
		LibertyContent::load();

	}

	/**
	 * Find this contact's own address xref row, wherever it actually is.
	 *
	 * Address data can land under any of several item codes registered in
	 * schema_inc.php ('#C' Contact, '#I' Invoice, '#R' Residential, '#S' Service,
	 * '#T' Tenant Address) — a site could add its own via the generic xref admin
	 * pages too, so the specific codes aren't a safe fixed list to check against.
	 * What every one of them shares is `liberty_xref_item.template = 'address'`,
	 * already loaded onto each row by loadXrefInfo() — filter on that instead of
	 * a hardcoded item tag. Scans already-loaded groups, no fresh query.
	 *
	 * A contact can have more than one address item populated at once (seen live
	 * — a contact with both '#C' and '#R'); prefers the first one that actually
	 * has a postcode (`xkey`), falling back to the first address-template row
	 * found at all so at least the free-text address (`xkey_ext`) still shows.
	 *
	 * @return \Bitweaver\Liberty\LibertyXref|null
	 */
	private function findAddressXref(): ?\Bitweaver\Liberty\LibertyXref {
		$fallback = null;
		foreach( $this->mXrefInfo->mGroups as $group ) {
			foreach( $group->mXrefs as $xref ) {
				if( ( $xref['template'] ?? '' ) !== 'address' ) {
					continue;
				}
				$fallback ??= $xref;
				if( !empty( $xref['xkey'] ) ) {
					return $xref;
				}
			}
		}
		return $fallback;
	}

	/**
	 * Validate and normalise $pParamHash before storing.
	 *
	 * Builds lc.title from organisation (business) — ContactPerson overrides this
	 * to build title from name parts instead, the same way, before delegating here.
	 *
	 * @param  array $pParamHash  Data to store; modified in place.
	 * @return bool  TRUE if valid; FALSE with $this->mErrors set on failure.
	 */
	public function verify( &$pParamHash ): bool {
		// make sure we're all loaded up if everything is valid
		if( $this->isValid() && empty( $this->mInfo ) ) {
			$this->load( TRUE );
		}

		// It is possible a derived class set this to something different
		if( empty( $pParamHash['content_type_guid'] ) ) {
			$pParamHash['content_type_guid'] = $this->mContentTypeGuid;
		}

		if( !empty( $this->mContentId ) ) {
			$pParamHash['content_id'] = $this->mContentId;
			$pParamHash['contact_store']['content_id'] = $this->mContentId;
		} else {
			unset( $pParamHash['content_id'] );
		}

		if( empty( $pParamHash['title'] ) ) {
			$pParamHash['title'] = $pParamHash['organisation'] ?? '';
		}
		$pParamHash['title'] = trim( $pParamHash['title'] );
		$pParamHash['contact_store']['xkey'] = $pParamHash['xkey'];
		if( array_key_exists( 'user_id', $pParamHash ) ) {
			$pParamHash['contact_store']['role_id'] = $pParamHash['user_id'] ? (int)$pParamHash['user_id'] : null;
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * Persist contact and its type xrefs inside a transaction.
	 *
	 * Calls verify() then LibertyContent::store(). On a new record also
	 * inserts the contact_address stub row. Writes contact_types xrefs
	 * (including $00 person-name and $01 organisation) if present in hash.
	 *
	 * @param  array $pParamHash  Data to persist; modified in place.
	 * @return bool  TRUE on success; FALSE with $this->mErrors set on failure.
	 */
	public function store( &$pParamHash ): bool {
		if( $this->verify( $pParamHash ) ) {

			// Start a transaction wrapping the whole insert into liberty

			$this->mDb->StartTrans();
			if ( LibertyContent::store( $pParamHash ) ) {
				$table = BIT_DB_PREFIX."contact";
				$atable = BIT_DB_PREFIX."contact_address";

				// mContentId will not be set until the secondary data has commited
				if( !empty( $pParamHash['contact_store']['content_id'] ) ) {
					$result = $this->mDb->associateUpdate( $table, $pParamHash['contact_store'], [ "content_id" => $this->mContentId ] );
				} else {
					$pParamHash['contact_store']['content_id'] = $pParamHash['content_id'];
					$pParamHash['contact_store']['parent_id'] = $pParamHash['content_id'];
					$pParamHash['contact_store']['address_id'] = $pParamHash['content_id'];
					$pParamHash['contact_store']['xkey'] = $pParamHash['xkey'];
					$this->mParentId = $pParamHash['contact_store']['parent_id'];
					$this->mContentId = $pParamHash['content_id'];
					$result = $this->mDb->associateInsert( $table, $pParamHash['contact_store'] );
					// Dummy contact addresss entry ... need edit page for address without using nlpg data
					unset($pParamHash['contact_store']['parent_id']);
					unset($pParamHash['contact_store']['xkey']);
					$result = $this->mDb->associateInsert( $atable, $pParamHash['contact_store'] );
				}
				// fContactTypesSubmitted (a hidden field alongside the checkboxes, see
				// edit_type_header.tpl) marks that this section was genuinely on the form -
				// an all-unchecked checkbox group sends no contact_types[] key at all, which
				// is otherwise indistinguishable from a caller (an import script, say) that
				// doesn't touch type tags at all and must leave existing ones alone. Confirmed
				// live 2026-08-29 via xdebug: the old `!empty($pParamHash['contact_types'])`
				// guard meant unchecking someone's only type tag silently did nothing at all.
				if( !empty( $pParamHash['fContactTypesSubmitted'] ) ) {
					$wantedTypes = $pParamHash['contact_types'] ?? [];

					// Type markers (sort_order=0) are excluded from mXrefInfo by design, so
					// read what's actually stored via getTypeMarkerXrefs() instead. P01 needs
					// no special-casing any more - it's a normal toggleable type like the rest.
					// Diff against existing rather than delete-all-then-reinsert, so an
					// unrelated add/remove doesn't reset an unchanged tag's entry_date.
					$existingTypeXrefs = $this->xrefType()->getTypeMarkerXrefs( $this->mContentId );
					$existingItems = array_keys( $existingTypeXrefs );
					foreach ( $existingTypeXrefs as $item => $xrefId ) {
						if ( !in_array( $item, $wantedTypes, true ) ) {
							$stepHash = [ 'xref_id' => $xrefId, 'expunge' => 3 ];
							$this->stepXref( $stepHash );
						}
					}
					foreach ( array_diff( $wantedTypes, $existingItems ) as $addedItem ) {
						$xrefHash = [
							'content_id' => $this->mContentId,
							'item'       => $addedItem,
							'fAddXref'   => 1,
						];
						$this->storeXref( $xrefHash );
					}
				}

				// ContactPerson-only: persist the structured prefix/forename/surname/
				// suffix as JSON on a dedicated NAME item, its own 'name' group
				// (sort_order=0, same hidden-from-grids mechanism as 'type' but
				// deliberately not that group itself - NAME isn't a real toggle, and
				// sharing 'type' leaked it into the P01/P02 picker, see LibertyXrefType's
				// own docblocks). lc.title itself now stores the plain surname-led
				// sort/display form directly (see ContactPerson::verify()), so this is
				// the only place the individual parts survive for the edit form to
				// reload. Gated on 'surname' being present, same signal
				// ContactPerson::verify() uses to detect a person save (ContactBusiness
				// never sends it). upsertXref() does the existing-or-add lookup.
				if( isset( $pParamHash['surname'] ) ) {
					$this->upsertXref( $this->mContentId, 'NAME', [
						'edit' => json_encode( [
							trim( $pParamHash['prefix'] ?? '' ),
							trim( $pParamHash['forename'] ?? '' ),
							trim( $pParamHash['surname'] ?? '' ),
							trim( $pParamHash['suffix'] ?? '' ),
						] ),
					] );
				}
				// load before completing transaction as firebird isolates results
				$this->load();
				$this->mDb->CompleteTrans();
			} else {
				$this->mDb->RollbackTrans();
				$this->mErrors['store'] = 'Failed to store this contact.';
			}
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * Delete this contact. Xref cleanup is LibertyContent::expunge()'s own job,
	 * not this method's — it already deletes every xref row for this content_id.
	 *
	 * @return bool TRUE on success; FALSE if the contact is not valid or the delete fails.
	 */
	public function expunge(): bool
	{
		if( !$this->isValid() ) {
			return false;
		}
		$contentId = (int)$this->mContentId;
		if( !LibertyContent::expunge() ) {
			return false;
		}
		// liberty removes the content, its xrefs and history, but not this package's own row: left behind it makes
		// load() find a contact with no content behind it.
		$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."contact` WHERE `content_id` = ?", [ $contentId ] );
		return true;
	}

	/** @return bool Always TRUE — contacts support comments. */
	public function isCommentable(){
		global $gBitSystem;
		return TRUE; // $gBitSystem->isFeatureActive( 'contact_post_comments' );
	}

	/**
	 * @param  int|null $pContentId  Defaults to $this->mContentId.
	 * @return string   URL to view.php for this contact.
	 */
	public function getDisplayUrl( $pContentId=NULL ) {
		global $gBitSystem;
		if( empty( $pContentId ) ) {
			$pContentId = $this->mContentId;
		}

		return CONTACT_PKG_URL.'view.php?content_id='.$pContentId;
	}

	/**
	 * @param  int|null $pContentId  Defaults to $this->mContentId.
	 * @return string   URL to edit.php for this contact. Overridden by a subtype whose own edit
	 *                  form lives in a different package entirely (e.g. contactwiki's own
	 *                  edit_wiki_indi.php/edit_wiki_group.php) - same polymorphic-override style as
	 *                  getDisplayUrl() above, so nothing that links to "edit this contact" (list
	 *                  pages, xref displays, etc.) needs to know which package actually owns the
	 *                  edit form for a given contact's concrete type.
	 */
	public function getEditUrl( $pContentId=NULL, $pMixed=NULL ) {
		if( empty( $pContentId ) ) {
			$pContentId = $this->mContentId;
		}

		return CONTACT_PKG_URL.'edit.php?content_id='.$pContentId;
	}

	/**
	 * Every content_type_guid the Contact-family "combined list" (list_contacts.php) should query
	 * across - contactperson/contactbusiness plus whatever any other contact-family package
	 * contributes via registerService('contact_content_type', $packageName, ['content_type_guid' =>
	 * [...]]) - same generic extension point fisheye's own getAllLayouts() uses for gallery layouts.
	 * Base contact has no hardcoded knowledge of contactwiki's own guids or package name anywhere -
	 * contactwiki's bit_setup_inc.php registers them, this just collects whatever's registered.
	 *
	 * @return string[]
	 */
	public static function getAllContentTypeGuids(): array {
		global $gLibertySystem;
		$guids = [ CONTACTPERSON_CONTENT_TYPE_GUID, CONTACTBUSINESS_CONTENT_TYPE_GUID ];
		foreach( (array)$gLibertySystem->getServiceValues( 'content_type_guid' ) as $extraGuids ) {
			$guids = array_merge( $guids, (array)$extraGuids );
		}
		return $guids;
	}

	/**
	 * The two-stage filter a contact list page offers: each content class (person, business, and
	 * whatever contact-family types other packages register) with the type tags available within
	 * it - the checkbox groups list_filter_inc.tpl renders.
	 *
	 * @param list<string> $pGuids     classes to offer
	 * @param array $pSelected          applyListFilter()'s result - marks what's ticked
	 * @return list<array{guid:string, name:string, checked:bool,
	 *               types:list<array{item:string, name:string, checked:bool}>}>
	 */
	public static function getListFilterOptions( array $pGuids, array $pSelected = [] ): array {
		global $gLibertySystem;
		$mark = function( array $pTypes ) use ( $pSelected ): array {
			foreach( $pTypes as &$type ) {
				$type['checked'] = in_array( $type['item'], $pSelected['items'] ?? [], true );
			}
			return $pTypes;
		};
		$ret = [];
		foreach( $pGuids as $guid ) {
			// Package guid too: a site's 'type' xref group can be registered at package level
			// ('contact') while its items are per type (merg).
			$ret[] = [
				'guid'    => $guid,
				'name'    => $gLibertySystem->getContentTypeName( $guid, true ) ?: $guid,
				'checked' => in_array( $guid, $pSelected['classes'] ?? [], true ),
				'types'   => $mark( ( new \Bitweaver\Liberty\LibertyXrefType( $guid, CONTACT_PKG_NAME ) )->getTypeMarkers() ),
			];
		}
		return $ret;
	}

	/**
	 * The managed lists a content type's contacts can be filtered by: every item of the type with the 'list' template,
	 * with the entries of its liberty_xref_list (indented tree order). One drop-down of lists and one of the chosen
	 * list's entries stay usable however many lists and entries there are.
	 *
	 * @param string $pGuid  content type guid (contactbusiness)
	 * @return array<string,array{title:string, entries:list<array{code:string,title:string,depth:int}>}>  keyed by list (item) name
	 */
	public static function getListFilterLists( string $pGuid ): array {
		global $gBitDb;
		$ret = [];
		foreach( $gBitDb->getAll(
			"SELECT `item`, `cross_ref_title` FROM `".BIT_DB_PREFIX."liberty_xref_item` WHERE `content_type_guid` = ? AND `template` = 'list' ORDER BY `sort_order`, `cross_ref_title`",
			[ $pGuid ]
		) ?: [] as $row ) {
			$entries = \Bitweaver\Liberty\liberty_xref_list_entries( $row['item'] );
			if( $entries ) {
				$ret[$row['item']] = [ 'title' => trim( $row['cross_ref_title'] ), 'entries' => $entries ];
			}
		}
		return $ret;
	}

	/**
	 * Apply the list choice from a list page's request ('list_filter' = list name, 'list_entry' = entry code, empty for
	 * anything in the list) to a getList() param hash as an 'xref_items' entry ('stock' or 'stock:pcb'; an entry matches its
	 * sub-entries too). Joins whatever xref_items the page already holds; the choice goes back into listInfo.ihash by the caller
	 * so paging keeps it.
	 *
	 * @param array $pListHash  getList() params, modified in place
	 * @param array $pRequest   usually $_REQUEST
	 * @param array $pLists     getListFilterLists() result, the only lists accepted
	 * @return array{list:string, entry:string}  what was applied, empty strings for none
	 */
	public static function applyListSelection( array &$pListHash, array $pRequest, array $pLists ): array {
		$list  = trim( (string)( $pRequest['list_filter'] ?? '' ) );
		$entry = trim( (string)( $pRequest['list_entry'] ?? '' ) );
		if( $list === '' || !isset( $pLists[$list] ) ) {
			return [ 'list' => '', 'entry' => '' ];
		}
		if( $entry !== '' && !in_array( $entry, array_column( $pLists[$list]['entries'], 'code' ), true ) ) {
			$entry = '';
		}
		$items = $pListHash['xref_items'] ?? [];
		$items = is_array( $items ) ? $items : array_filter( array_map( 'trim', explode( ',', (string)$items ) ) );
		$items[] = $entry !== '' ? $list.':'.$entry : $list;
		$pListHash['xref_items'] = array_values( $items );
		return [ 'list' => $list, 'entry' => $entry ];
	}

	/**
	 * Apply the class/type filter from a list page's request to a getList() param hash. Classes
	 * ('content_class') narrow content_type_guid; type tags ('xref_items') narrow within them via
	 * liberty's generic xref_items list filter - a ticked class with none of its own types ticked
	 * still lists all its members (xref_items_exempt_types); with no class ticked, the ticked types
	 * alone decide. Either arrives as checkbox arrays or
	 * as the comma-separated form pagination links carry; the comma-separated form goes back into
	 * listInfo.ihash so paging keeps the filter. Nothing ticked = every allowed class, no type filter.
	 *
	 * @param array $pListHash      getList() params, modified in place
	 * @param array $pRequest       usually $_REQUEST
	 * @param list<string> $pAllowedGuids
	 * @return array{classes:list<string>, items:list<string>}  what was applied, for the form
	 */
	public static function applyListFilter( array &$pListHash, array $pRequest, array $pAllowedGuids ): array {
		$asList = fn( $v ) => array_values( array_filter( array_map( 'trim', is_array( $v ) ? $v : explode( ',', (string)$v ) ) ) );
		$classes = array_values( array_intersect( $asList( $pRequest['content_class'] ?? '' ), $pAllowedGuids ) );
		$items = $asList( $pRequest['xref_items'] ?? '' );

		unset( $pListHash['xref_items'], $pListHash['xref_items_exempt_types'] );
		// Which classes own any of the ticked types - those are listed too, whether or not their
		// class box is ticked (list_wiki's row layout: "All" on one row, specific types on another).
		$filtered = [];
		if( $items ) {
			foreach( self::getListFilterOptions( $pAllowedGuids ) as $class ) {
				if( array_intersect( array_column( $class['types'], 'item' ), $items ) ) {
					$filtered[] = $class['guid'];
				}
			}
		}
		$pListHash['content_type_guid'] = array_values( array_unique( array_merge( $classes, $filtered ) ) ) ?: $pAllowedGuids;
		if( $items ) {
			$pListHash['xref_items'] = $items;
			// Only a class actually ticked with none of its own types ticked keeps all its members -
			// with no class ticked at all, the ticked types alone decide (Composer alone = composers).
			$pListHash['xref_items_exempt_types'] = array_values( array_diff( $classes, $filtered ) );
		}
		return [ 'classes' => $classes, 'items' => $items ];
	}

	/**
	 * @param  string|null $pLinkText  Unused — link text is derived from mInfo.
	 * @param  array|null  $pMixed     mInfo-style hash; must contain content_id and title.
	 * @param  string|null $pAnchor    Unused.
	 * @return string      HTML anchor element.
	 */
	public function getDisplayLink( $pLinkText=NULL, $pMixed=NULL, $pAnchor=NULL ) {
		if ( $this->mContentId != $pMixed['content_id'] ) $this->load($pMixed['content_id']);

		$ret = ( empty( $this->mInfo['content_id'] ) )
			? '<a href="' . $this->getDisplayUrl( $pMixed['content_id'] ) . '">' . $pMixed['title'] . '</a>'
			: '<a href="' . $this->getDisplayUrl( $pMixed['content_id'] ) . '">' . "Contact - " . $this->mInfo['title'] . '</a>';
		return $ret;
	}

	/**
	 * @param  array|null $pHash     mInfo-style hash; defaults to $this->mInfo.
	 * @param  bool       $pDefault  Unused; kept for LibertyContent interface compatibility.
	 * @return string|null           Prefixed title ("Contact - <name>") or null if empty.
	 */
	public function getTitle( $pHash = NULL, $pDefault=TRUE ) {
		$ret = NULL;
		if( empty( $pHash ) ) {
			$pHash = &$this->mInfo;
		} else {
			if ( $this->mContentId != $pHash['content_id'] ) {
				$this->load($pHash['content_id']);
				$pHash = &$this->mInfo;
			}
		}

		if( !empty( $pHash['title'] ) ) {
			$ret = "Contact - ".$this->mInfo['title'];
		} elseif( !empty( $pHash['content_name'] ) ) {
			$ret = $pHash['content_name'];
		}
		return $ret;
	}

	/**
	 * Return a paged list of contacts matching filter criteria.
	 *
	 * Recognised keys in $pParamHash: user_id (filters by linked user; stored in con.role_id), find_xref,
	 * find_title, sort_mode, max_records, offset.
	 * Sets $pParamHash['cant'] and $pParamHash['listInfo'] on return.
	 *
	 * find_location/find_postcode aren't handled here — they depended on
	 * address_postcode, which no real site populates any more (postcode lookup is
	 * moving to mapper/OSM instead). The search UI still shows those fields; they
	 * currently do nothing.
	 *
	 * TODO: "filter/search a content list by an xref attribute" needs one proper,
	 * generic mechanism — not another one-off patch per attribute. find_xref below
	 * (unscoped LIKE on any item's xkey), the removed type-tag filter (P01/B0x),
	 * find_location/find_postcode's future postcode/address replacement, and
	 * export_contacts.php's hand-rolled per-item subqueries are all the same
	 * underlying gap, not four separate ones. The lookup*() family on
	 * LibertyContent (lookupTitles/lookupByXref/lookupXrefByTemplate) covers
	 * finding a single value; this would be its list-filtering sibling.
	 *
	 * @param  array $pParamHash  Filter and pagination params; modified in place.
	 * @return array              Flat array of result row hashes.
	 */
	public function getList( &$pParamHash ) {
		global $gBitSystem, $gBitUser;

		// Contacts are looked up by name, so a list with no sort chosen runs A to Z, not by last modified.
		if( empty( $pParamHash['sort_mode'] ) ) {
			$pParamHash['sort_mode'] = 'title_asc';
		}
		LibertyContent::prepGetList( $pParamHash );

		$selectSql = '';
		$joinSql = '';
		$whereSql = '';
		$bindVars = [];

		// content_type_guid filter: single value by default (this class's own
		// type, same as always), or $pParamHash['content_type_guid'] to override -
		// scalar for a single type, array for several (e.g. list_contacts.php
		// combining contactperson+contactbusiness in one query instead of merging
		// two separately-paginated getList() calls after the fact). $typeSql goes
		// in $query/$query_cant's fixed WHERE position (both must stay identical -
		// they share $bindVars); $typeGuids is always an array from here on so the
		// two array_push() call sites below don't need to care which case it is.
		$typeGuids = $pParamHash['content_type_guid'] ?? $this->mContentTypeGuid;
		if( is_array( $typeGuids ) ) {
			$typeSql = "lc.`content_type_guid` IN (" . implode( ',', array_fill( 0, count( $typeGuids ), '?' ) ) . ")";
		} else {
			$typeSql = "lc.`content_type_guid` = ?";
			$typeGuids = [ $typeGuids ];
		}

		if ( isset( $pParamHash['user_id'] ) ) {
			array_push( $bindVars, ...$typeGuids );
			if ( $pParamHash['user_id'] > 0 ) {
				$whereSql .= " AND con.`role_id` = ? ";
				$bindVars[] = (int)$pParamHash['user_id'];
			}
		}

		// this will set $sort_mode, $max_records and $offset
		extract( $pParamHash );



		if ( !isset( $pParamHash['user_id'] ) ) {
			array_push( $bindVars, ...$typeGuids );
		}

		$this->getServicesSql( 'content_list_sql_function', $selectSql, $joinSql, $whereSql, $bindVars, NULL, $pParamHash );

		// No event_time filter: contact itself never sets event_time, and a contact-family type
		// that does (contactwiki's dob/formed date, so wiki contacts sort by date in calendar) uses
		// it as a date, not an end date - the old default "Active" filter (event_time 0 or in the
		// future) silently hid every one of those from every list.


		// Identifier search: any live xref value - xkey (numbers, codes) or xkey_ext (a Wikidata qid,
		// MusicBrainz/Discogs id...) - as an EXISTS, so a contact matching on two xrefs isn't listed
		// twice. Still the unscoped "any item" search getList()'s own TODO describes.
		if( isset( $find_xref ) and is_string( $find_xref ) and trim( $find_xref ) <> '' ) {
			$whereSql .= " AND EXISTS ( SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` cy WHERE cy.`content_id` = con.`content_id` AND cy.`end_date` IS NULL AND ( UPPER( cy.`xkey` ) LIKE ? OR UPPER( cy.`xkey_ext` ) LIKE ? ) ) ";
			$bindVars[] = '%'.strtoupper( trim( $find_xref ) ).'%';
			$bindVars[] = '%'.strtoupper( trim( $find_xref ) ).'%';
			$pParamHash["listInfo"]["ihash"]["find_xref"] = $find_xref;
		}

		if( isset( $find_title ) and is_string( $find_title ) and $find_title <> '' ) {
			$whereSql .= " AND UPPER( lc.`title` ) like ? ";
			$bindVars[] = '%' . strtoupper( $find_title ). '%';
			$pParamHash["listInfo"]["ihash"]["find_title"] = $find_title;
		}

		$query = "SELECT con.`content_id` as content_id, con.*, lc.*
			FROM `".BIT_DB_PREFIX."contact` con
			LEFT JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = con.`content_id`
			$joinSql
			WHERE $typeSql $whereSql
			ORDER BY ".$this->mDb->convertSortmode( $sort_mode );

		$query_cant = "SELECT COUNT( * )
			FROM `".BIT_DB_PREFIX."contact` con
			LEFT JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.content_id = con.content_id
			$joinSql WHERE $typeSql $whereSql ";
		$result = $this->mDb->query( $query, $bindVars, $max_records, $offset );

		$ret = [];
		while( $res = $result->fetchRow() ) {
			// Per-row xref lookup rather than a JOIN in the main query — cheap at
			// list-page scale (max_records already caps this), and lets further
			// enrichment fields be added here the same way instead of growing the
			// query itself. See getList()'s own docblock re: the postcode/address
			// rebuild this is standing in for.
			// Row's own type AND the package-level 'contact' guid - sites register the address items
			// (#C/#I/#R/#S/#T) either way (package-level on older sites, per type on newer ones).
			$address = LibertyContent::lookupXrefByTemplate( $res['content_id'], 'address', $res['content_type_guid'], 'contact' );
			$res['house'] = $address['xkey_ext'] ?? null;
			$res['postcode'] = $address['xkey'] ?? null;
			// Per-row content_type_guid, not $this->mContentTypeGuid — a combined
			// multi-type call (content_type_guid passed as an array, see above)
			// returns rows of more than one type in the same result set, and
			// countXrefEntries() needs the row's own type to find the right
			// xref_item/xref_group definitions - by convention Bxx items are only
			// registered under 'contactbusiness', Pxx only under 'contactperson',
			// and the two sets don't overlap. Correct for the single-type case too,
			// since $res['content_type_guid'] just equals $this->mContentTypeGuid
			// there.
			$res['refs'] = LibertyContent::countXrefEntries( $res['content_id'], $res['content_type_guid'], $this->mPackageGuid );
			$ret[] = $res;
		}
		$pParamHash["cant"] = $this->mDb->getOne( $query_cant, $bindVars );
		$pParamHash["listInfo"]["count"] = $pParamHash["cant"];

		LibertyContent::postGetList( $pParamHash );
		// Other contact-family packages can fill in their own rows' extra list information
		// (contactwiki's wiki summary: types, dates, Wikidata) - registered as a
		// 'contact_list_row_function' callable taking the rows by reference. A row they fill gets a
		// 'summary_tpl' that list.tpl's Information cell shows in place of an address.
		global $gLibertySystem;
		foreach( (array)$gLibertySystem->getServiceValues( 'contact_list_row_function' ) as $rowFunction ) {
			if( is_callable( $rowFunction ) ) {
				$rowFunction( $ret );
			}
		}

		return $ret;
	}
}
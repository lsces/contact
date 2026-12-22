{* Contact list filter by a package's managed list (liberty_xref_list): pick the list (Food, Stock, Accounts...), then one
   of its entries or "anything in the list". Two drop-downs however many lists and entries there are; the entry
   drop-down is refilled from the list chosen. Expects $listFilterLists (Contact::getListFilterLists()) and $listChoice
   (what applyListSelection() applied); shows nothing when the content type has no lists. *}
{strip}
{if $listFilterLists}
	<div class="contact-list-lists col-xs-12">
		<label>{tr}List{/tr}:&nbsp;
			<select name="list_filter" id="list_filter" class="input-small">
				<option value="">{tr}(any){/tr}</option>
				{foreach from=$listFilterLists key=listName item=list}
					<option value="{$listName|escape}"{if $listChoice.list eq $listName} selected="selected"{/if}>{$list.title|escape}</option>
				{/foreach}
			</select>
		</label>
		<label>{tr}Entry{/tr}:&nbsp;
			<select name="list_entry" id="list_entry" class="input-small">
				<option value="">{tr}(anything in the list){/tr}</option>
			</select>
		</label>
	</div>
	<script type="text/javascript">
	(function() {ldelim}
		var data = {$listFilterJson nofilter}, lists = data.lists, chosen = data.chosen;
		var listBox = document.getElementById( 'list_filter' ), entryBox = document.getElementById( 'list_entry' );
		function fill() {ldelim}
			var first = entryBox.options[0];
			entryBox.innerHTML = '';
			entryBox.appendChild( first );
			entryBox.disabled = !lists[listBox.value];
			( lists[listBox.value] ? lists[listBox.value].entries : [] ).forEach( function( e ) {ldelim}
				var o = document.createElement( 'option' );
				o.value = e.code;
				o.textContent = '   '.repeat( e.depth ) + e.title;
				o.selected = ( e.code === chosen );
				entryBox.appendChild( o );
			{rdelim} );
		{rdelim}
		listBox.addEventListener( 'change', function() {ldelim} chosen = ''; fill(); {rdelim} );
		fill();
	{rdelim})();
	</script>
{/if}
{/strip}

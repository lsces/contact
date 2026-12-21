{strip}
<div class="display contact">
	<div class="header">
		<h1>{$page_title|default:"Import Contacts"|escape}</h1>
	</div>
	<div class="body">
		<div class="bitnav">
			<ul class="pagination">
				<li class="bitnav-picker">
					{form id="contactUploadForm" enctype="multipart/form-data" action="{$smarty.server.SCRIPT_NAME|escape}"}
						<input type="file" name="csv_file" accept=".csv,text/csv" />
					{/form}
				</li>
				<li class="bitnav-gap"><button type="submit" form="contactUploadForm">{tr}Upload &amp; Load{/tr}</button></li>
			</ul>
		</div>

		{if $csvFile}
			<p>{tr}File{/tr}: <code>{$csvFile|escape}</code></p>
			<p>
				<strong>{$loaded}</strong> {tr}records imported{/tr}.
				{if $updated}<strong>{$updated}</strong> {tr}records updated{/tr}.{/if}
				{if $skipped}<strong>{$skipped}</strong> {tr}rows skipped{/tr}.{/if}
				{if $deleted}<strong>{$deleted}</strong> {tr}records cleared first{/tr}.{/if}
			</p>
		{/if}

		{if $errors}
			<h3>{tr}Errors / warnings{/tr}</h3>
			<ul>
				{foreach $errors as $msg}
					<li>{$msg|escape}</li>
				{/foreach}
			</ul>
		{/if}
	</div>
</div>
{/strip}

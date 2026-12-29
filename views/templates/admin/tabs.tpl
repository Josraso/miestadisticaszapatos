<div class="panel">
    {foreach from=$mez_groups key=mez_group item=mez_tabs}
        <p style="margin:0 0 4px"><strong>{$mez_group|escape:'html':'UTF-8'}</strong></p>
        <ul class="nav nav-pills" style="margin-bottom:12px">
            {foreach from=$mez_tabs item=mez_tab}
                <li{if $mez_tab.active} class="active"{/if}><a href="{$mez_tab.url|escape:'html':'UTF-8'}">{$mez_tab.title|escape:'html':'UTF-8'}</a></li>
            {/foreach}
        </ul>
    {/foreach}
    <ul class="nav nav-pills">
        <li{if $mez_settings_active} class="active"{/if}><a href="{$mez_settings_url|escape:'html':'UTF-8'}"><i class="icon-cogs"></i> Ajustes</a></li>
    </ul>
</div>

<div class="panel">
    <div class="panel-heading"><i class="icon-bar-chart"></i> {$mez_title|escape:'html':'UTF-8'}</div>
    <p>{$mez_intro|escape:'html':'UTF-8'}</p>

    <form method="get" action="{$mez_action|escape:'html':'UTF-8'}" class="well">
        {foreach from=$mez_hidden key=mez_name item=mez_value}
            <input type="hidden" name="{$mez_name|escape:'html':'UTF-8'}" value="{$mez_value|escape:'html':'UTF-8'}">
        {/foreach}
        <div class="row">
            {foreach from=$mez_fields item=mez_field}
                <div class="col-lg-2 col-md-3 col-sm-4 col-xs-6 form-group" style="min-height:62px">
                    <label for="{$mez_field.name|escape:'html':'UTF-8'}">{$mez_field.label|escape:'html':'UTF-8'}</label>
                    {if $mez_field.type == 'select'}
                        <select name="{$mez_field.name|escape:'html':'UTF-8'}" id="{$mez_field.name|escape:'html':'UTF-8'}" class="form-control">
                            {foreach from=$mez_field.options item=mez_option}
                                <option value="{$mez_option.value|escape:'html':'UTF-8'}"{if $mez_option.selected} selected="selected"{/if}>{$mez_option.text|escape:'html':'UTF-8'}</option>
                            {/foreach}
                        </select>
                    {elseif $mez_field.type == 'date'}
                        <input type="text" name="{$mez_field.name|escape:'html':'UTF-8'}" id="{$mez_field.name|escape:'html':'UTF-8'}" value="{$mez_field.value|escape:'html':'UTF-8'}" class="form-control mez-date" placeholder="dd/mm/aaaa" autocomplete="off">
                    {else}
                        <input type="number" min="1" name="{$mez_field.name|escape:'html':'UTF-8'}" id="{$mez_field.name|escape:'html':'UTF-8'}" value="{$mez_field.value|escape:'html':'UTF-8'}" class="form-control">
                    {/if}
                </div>
            {/foreach}
        </div>
        <button type="submit" class="btn btn-primary"><i class="icon-search"></i> Ver</button>
        {if $mez_has_csv}
            <a href="{$mez_csv_url|escape:'html':'UTF-8'}" class="btn btn-default"><i class="icon-download"></i> Exportar CSV</a>
        {/if}
    </form>

    {foreach from=$mez_notes item=mez_note}
        <div class="alert alert-info">{$mez_note|escape:'html':'UTF-8'}</div>
    {/foreach}

    {if $mez_tiles}
        <div class="row">
            {foreach from=$mez_tiles item=mez_tile}
                <div class="col-md-3 col-sm-6">
                    <div class="well text-center" style="min-height:112px">
                        <div>{$mez_tile.label|escape:'html':'UTF-8'}</div>
                        <div style="font-size:22px;line-height:1.5"><strong>{$mez_tile.value|escape:'html':'UTF-8'}</strong></div>
                        <div class="text-muted">{$mez_tile.note|escape:'html':'UTF-8'}</div>
                    </div>
                </div>
            {/foreach}
        </div>
    {/if}

    {foreach from=$mez_matrix item=mez_supplier}
        <h4>{$mez_supplier.name|escape:'html':'UTF-8'}: {$mez_supplier.units|intval} unidades, {$mez_supplier.cost|escape:'html':'UTF-8'}</h4>
        <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th>Referencia</th><th>Producto</th><th>Color</th>
                        {foreach from=$mez_supplier.sizes item=mez_size}<th class="text-center">{$mez_size|escape:'html':'UTF-8'}</th>{/foreach}
                        <th class="text-right">Total</th><th class="text-right">Coste</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach from=$mez_supplier.lines item=mez_line}
                        <tr>
                            <td>{$mez_line.reference|escape:'html':'UTF-8'}</td>
                            <td>{$mez_line.product|escape:'html':'UTF-8'}</td>
                            <td>{$mez_line.color|escape:'html':'UTF-8'}</td>
                            {foreach from=$mez_supplier.sizes item=mez_size}<td class="text-center">{if isset($mez_line.cells[$mez_size])}<strong>{$mez_line.cells[$mez_size]|intval}</strong>{/if}</td>{/foreach}
                            <td class="text-right">{$mez_line.units|intval}</td>
                            <td class="text-right">{$mez_line.cost|escape:'html':'UTF-8'}</td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
    {/foreach}

    {foreach from=$mez_tables item=mez_table}
        {if $mez_table.title}<h4>{$mez_table.title|escape:'html':'UTF-8'}</h4>{/if}
        {if $mez_table.rows}
            <div class="table-responsive">
                <table class="table table-striped table-hover">
                    <thead>
                        <tr>{foreach from=$mez_table.columns item=mez_column}<th{if $mez_column[1] != 'text' && $mez_column[1] != 'date' && $mez_column[1] != 'state'} class="text-right"{/if}>{$mez_column[0]|escape:'html':'UTF-8'}</th>{/foreach}</tr>
                    </thead>
                    <tbody>
                        {foreach from=$mez_table.rows item=mez_row}
                            <tr>
                                {foreach from=$mez_row item=mez_cell}
                                    <td{if $mez_cell.num} class="text-right"{/if}>{if $mez_cell.url}<a href="{$mez_cell.url|escape:'html':'UTF-8'}">{$mez_cell.text|escape:'html':'UTF-8'}</a>{elseif $mez_cell.class}<span class="{$mez_cell.class|escape:'html':'UTF-8'}">{$mez_cell.text|escape:'html':'UTF-8'}</span>{else}{$mez_cell.text|escape:'html':'UTF-8'}{/if}</td>
                                {/foreach}
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
            {if $mez_table.main && $mez_pages > 1}
                <p>{$mez_table.total|intval} filas. Página {$mez_page|intval} de {$mez_pages|intval}. El CSV las lleva todas.</p>
                <ul class="pagination">
                    {if $mez_prev}<li><a href="{$mez_prev|escape:'html':'UTF-8'}">Anterior</a></li>{/if}
                    {foreach from=$mez_links item=mez_link}<li{if $mez_link.active} class="active"{/if}><a href="{$mez_link.url|escape:'html':'UTF-8'}">{$mez_link.n|intval}</a></li>{/foreach}
                    {if $mez_next}<li><a href="{$mez_next|escape:'html':'UTF-8'}">Siguiente</a></li>{/if}
                </ul>
            {/if}
        {else}
            <div class="alert alert-info">No hay nada que enseñar con estos filtros.</div>
        {/if}
    {/foreach}
    {if !$mez_tables && !$mez_matrix}
        <div class="alert alert-info">No hay nada que pedir con estos filtros.</div>
    {/if}
</div>
{literal}
<script>
window.addEventListener('load', function () {
    var $ = window.jQuery;
    if ($ && $.fn.datepicker) {
        $('.mez-date').datepicker({dateFormat: 'dd/mm/yy', firstDay: 1});
    }
});
</script>
{/literal}

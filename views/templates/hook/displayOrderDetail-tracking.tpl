{* the storefront escapes every variable (escape_html) *}
<section id="vg-postnord-displayorderdetail-tracking" class="box">
  <h3>{$shipments_header}</h3>
  <table class="table table-striped table-bordered">
    <thead class="thead-default">
      <tr>
        <th>{$sent_header}</th>
        <th>{$codes_header}</th>
      </tr>
    </thead>
    <tbody>
      {foreach from=$shipments item=shipment}
        <tr>
          <td>{$shipment.sent}</td>
          <td>
            {foreach from=$shipment.parcels item=parcel name=parcels}
              <a href="{$parcel.url}" target="_blank" rel="noopener noreferrer">{$parcel.code}</a>{if !$smarty.foreach.parcels.last}<br/>{/if}
            {/foreach}
          </td>
        </tr>
      {/foreach}
    </tbody>
  </table>
</section>

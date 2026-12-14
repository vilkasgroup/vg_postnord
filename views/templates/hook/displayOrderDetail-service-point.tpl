{if $service_point}
  {* the markup of the addresses: box in the classic theme, col-sm-6 and card in both it and hummingbird *}
  <div class="col-sm-6 mb-4" id="vg-postnord-displayorderdetail-service-point">
    <article id="pickup-address" class="address box card">
      <div class="card-body">
        <p class="address-header"><strong>{$service_point_header}</strong></p>
        {assign var="pickup_address" value=$service_point['deliveryAddress']}
        <address class="address-body">
          {$service_point['name']}<br/>
          {$pickup_address['streetName']} {$pickup_address['streetNumber']}<br/>
          {$pickup_address['postalCode']} {$pickup_address['city']}
        </address>
      </div>
    </article>
  </div>
  {* and move it next to other addresses, before the row's clearfix so that the boxes after it don't flow around it *}
  <script type="text/javascript">
    const target = document.querySelector("div.addresses");
    if (target) {
      const source = document.getElementById("vg-postnord-displayorderdetail-service-point");
      target.insertBefore(source, target.querySelector(":scope > .clearfix"));
    }
  </script>
{/if}

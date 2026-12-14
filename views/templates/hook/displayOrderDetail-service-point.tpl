{if service_point}
  <div class="col-lg-6 col-md-6 col-sm-6" id="vg-postnord-displayorderdetail-service-point">
    <article id="pickup-address" class="address box">
      <p class="address-header"><strong>{$service_point_header}</strong></p>
      {assign var="pickup_address" value=$service_point['deliveryAddress']}
      <address class="address-body">
        {$service_point['name']}<br/>
        {$pickup_address['streetName']} {$pickup_address['streetNumber']}<br/>
        {$pickup_address['postalCode']} {$pickup_address['city']}
      </address>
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

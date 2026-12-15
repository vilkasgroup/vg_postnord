$(document).ready(function () {
    const $servicePointTable = $('body').find('.vg-postnord-service-point-id-picker');
    const $tableBody = $servicePointTable.find('tbody');
    const servicePointValue = $('#vg_postnord_booking_servicepointid_value').val();
    const ajaxurl = $('#vg_postnord_edit_booking').data('ajaxurl');
    const idOrder = $('#vg_postnord_booking_id_order').val();
    $servicePointTable.find('thead').remove()
    
    // dynamic selector for some other modules that show the basket differently
    $('body').on('click', '#vg_postnord_booking_button', function (e) {
        e.preventDefault();
        
        const $button = $(this).find('button');
        const $buttonText = $button.html()
        const zipcode = $('#vg_postnord_booking_postcode').val();

        $button.prop('disabled', true);
        $('#save-button').prop('disabled', true);

        $button.html(`  
            <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
            <span class="sr-only">Loading...</span>
        `)
        // request the pickup points
        $.ajax({
            type: "POST",
            url: ajaxurl,
            data: {
                idOrder,
                zipcode
            },
        }).done(function (resp) {
            // render the results
            try {
                let servicePoint = resp

                if (typeof resp === 'string') {
                    servicePoint = JSON.parse(resp)
                }

                if (Array.isArray(servicePoint) && servicePoint.length === 0) {
                    // keep the rows, so that the current point stays chosen
                    $tableBody.find('.vg-postnord-no-results').remove();
                    const message = $('#vg_postnord_edit_booking').data('no-results') || 'No pickup points found.';
                    $tableBody.append($('<tr class="vg-postnord-no-results">').append(
                        $('<td colspan="2">').append($('<div class="alert alert-warning">').text(message))
                    ));
                } else if (Array.isArray(servicePoint)) {
                    $tableBody.empty();
                    servicePoint.forEach((element, i) => {
                        $tableBody.append(renderPickupPoint(element, i, servicePointValue))
                    });
                }
            } catch (error) {
                $tableBody.html(`<h3 class="alert alert-warning"> Error while fetching data. </h3>`);
                console.error(error)
                console.error(resp)
            }
            $('#save-button').prop('disabled', false);
        }).fail(function (jqXHR, textStatus) {
            console.error(jqXHR);

            // {error: "..."} from the module, {status: false, message: "..."} from PrestaShop's permission check
            const error = jqXHR.responseJSON
            const message = (error && (error.error || error.message)) || jqXHR.statusText
            $tableBody.empty().append($('<h3 class="alert alert-warning">').text(message));
        }).always(function () {
            $button.prop('disabled', false);
            $button.html($buttonText)
            $('#vg_postnord_booking').find('.d-none').removeClass('d-none')
        });

    });

    /**
     * Render one pickup point as a table row, data from the pickup point api
     *
     * The elements are built with jQuery and PostNord's data is set with .val() and a text node, so it is never
     * parsed as HTML.
     */
    function renderPickupPoint($servicePoint, $i, servicePointValue) {
        console.debug($servicePoint);
        const { servicePointId, servicePointDetail } = $servicePoint

        const $radio = $('<input type="radio" name="vg_postnord_booking[servicepointid]" required="required" class="form-check-input">')
            .attr('id', 'vg_postnord_booking_servicepointid_' + $i)
            .attr('checked', servicePointId == servicePointValue)
            .val(servicePointId);

        const $label = $('<label class="form-check-label">').append(
            $radio,
            $('<i class="form-check-round">'),
            // the space the old HTML template had between the icon and the text
            document.createTextNode(' ' + (servicePointDetail === null || servicePointDetail === undefined ? '' : servicePointDetail))
        );

        return $('<tr>').append(
            $('<td>').append($('<div class="form-check form-check-radio form-radio">').append($label))
        );
    }

    // trigger search when changing service point to prefill the results
    $('body').on('click', '#vg_postnord_booking_change_service_point_button', function (e) {
        e.preventDefault()

        $('#vg_postnord_booking_button_search').click()
        
        $('.vg-postnord-booking-change-service-point-button').remove()
    })
    
    if(!servicePointValue){
        $('#vg_postnord_booking_change_service_point_button').click()
    }
});

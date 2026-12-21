---
permalink: /docs/
title: "PrestaShop PostNord Documentation"
---

## Installation

### Download the latest release

You can download the latest release from the [GitHub Releases](https://github.com/vilkasgroup/vg_postnord/releases/latest) page.

Download the generated zip file, not the automatically generated "Source code" packages.

### Upload the module to your shop

In your shop admin `Module Manager` use the "Upload module" button to upload the module into your shop.

{% include figure image_path="/assets/images/upload_module.png" alt="Upload module screenshot" caption="" %}

The same upload button can be used to update the module.

## Configuration

The module's settings are in `Module Manager`: find PostNord and click "Configure".

### Requirements

You need these from PostNord:

* an API key
* your customer number (Party ID)

### Basic settings

* **Debug mode**: writes more detailed logs, including customer details. Turn it on only while troubleshooting.
* **Fetch both labels**: fetches the return label together with the shipping label.
* **Different return address**: see [Return address](#return-address).
* **PostNord issuer country**: the country of your PostNord agreement.
* **PostNord hostname**: the PostNord API's address, usually `atapi2.postnord.com`.
* **PostNord API key**: the API key you got from PostNord.
* **Party ID**: your 8 or 10 digit customer number at PostNord. It is checked with PostNord when you save.
* **EORI number**: needed for customs declarations.
* **Default tariff number**: the HS tariff number filled in on new customs declaration lines.
* **Label paper size**: A4, A5 or LABEL.

The module writes its logs in the shop's `var/logs` folder, one file per month: `postnord-YYYY-MM.log` and
`postnord-client-YYYY-MM.log`. The last 3 months are kept.

### Carrier settings

#### Create carrier configurations

Using PrestaShop default configuration create the carriers you want for the site. For example: Create two carriers:

* PostNord home delivery
* PostNord pickup locations

And configure areas, prices and other settings as usual with PrestaShop.

In the next step we will configure these carriers to use PostNord.

#### Configure carriers to use PostNord

Save the hostname and API key in the basic settings first: the "Carrier Delivery Method Settings" section loads
PostNord's services with them. It then has these settings for each of the shop's carriers:

* **Service code**: the PostNord service the carrier uses, e.g. "19, MyPack Collect (FI => ALL)". The first country
  is where the parcel is delivered and the second the countries it can be sent from. A carrier without a service
  code isn't a PostNord carrier: the module does nothing for it.
* **Enable pickup point selection**: shows the pickup point selector to the customer at checkout. Turn it on for
  services delivered to a pickup point, such as MyPack Collect.
* **Service codes for pickup**: limits the pickup points to the given types, as a comma separated list of the type
  codes listed in the "Notes" below the settings, e.g. `38` for service points in Finland. Leave it empty to show all
  types.
* **Additional service codes**: the additional services, such as SMS notification, that new bookings of this carrier
  get. They can be changed for each booking.

{% include figure image_path="/assets/images/carrier_settings.png" alt="Carrier settings for one carrier" caption="" %}

For the example carriers above:

* PostNord home delivery: a home delivery service, pickup point selection off.
* PostNord pickup locations: e.g. "19, MyPack Collect", pickup point selection on.

### Sender address

The "Shop Address Setting" section is the sender of your shipments: it's printed on the labels.

{% include figure image_path="/assets/images/sender_address.png" alt="Sender address settings" caption="" %}

### Return address

Return labels send the parcel back to the sender address. If returns should go to another address, turn on
"Different return address" in the basic settings and save: the "Return Address Setting" section appears. A field
left empty there uses the sender address's value.

### Employee permissions

Employees who aren't SuperAdmins need these permissions in `Advanced Parameters > Team > Permissions`:

* On the module (`Modules` tab, PostNord): view. Without it the PostNord section and buttons on the order page and
  the "Fetch label (PostNord)" bulk action aren't shown at all.
* On the `PostNord Shipments` menu item:
  * view: the shipment list and showing labels that have already been fetched
  * add: creating bookings and fetching labels from PostNord
  * edit: editing bookings

When upgrading from 1.1.6 or older, the module gives view, add and edit on `PostNord Shipments` to every profile that
had view permission on the module or on `PostNord Shipments`, so the employees who used the module can keep using it.

-----------------

## Pickup points in the storefront

When the customer chooses a carrier with pickup point selection at checkout, the pickup points near the delivery
address's postal code are shown below it. The first one is chosen for the customer. They can choose another one, or
search with another postal code.

![Pickup points at checkout]({{ "/assets/images/checkout_pickup_points.png" | relative_url }})

The chosen pickup point is shown on the order confirmation page and in the customer's order details, together with
the tracking links of the order's shipments once they have been sent.

### Orders without a pickup point

An order can arrive without a pickup point, e.g. from a one-page checkout that doesn't show the selector. The module
then gives it the pickup point nearest to the delivery address. If PostNord can't be reached at that moment, or the
order is changed from a home delivery carrier to a pickup point carrier later, the nearest pickup point is chosen when
the booking is sent. Changing the order from one pickup point carrier to another keeps the chosen pickup point:
change it by editing the booking.

### Pickup point in emails

This module adds a `{postnord_service_point}` placeholder to the order confirmation template variables,
which contains information about the selected pickup point for the order. If you want to display the information,
you will have to add the placeholder to the template manually.

There's also a variable without html for use in text-based emails: `{postnord_service_point_no_html}`

## Generating labels

### From the order page

The order page has a PostNord section with the order's pickup point and its bookings. A booking is one shipment at
PostNord.

![PostNord section on the order page]({{ "/assets/images/order_page_bookings.png" | relative_url }})

* **Create booking and fetch label** sends the order to PostNord at once and opens the label. The same button is in
  the order page's header and in the order list's order preview. The booking gets the carrier's additional services
  and the pickup point. On the order's first booking it has one parcel without weight or dimensions; later bookings
  copy the parcels and customs declaration of the previous one.
* **Create booking** creates the booking without sending it, and opens it for editing. Use it when the weight, the
  number of parcels or a customs declaration matters. To send it, click "Fetch label" in the bookings table.

When a booking is sent:

* The order's status changes to "Shipped", which sends PrestaShop's shipped email to the customer, with a link to
  track the shipment at PostNord.
* The order gets the tracking number of the shipment's first parcel. All parcels' tracking numbers are in the
  bookings table.
* If "Fetch both labels" is on, the return label is fetched too. Otherwise the "Fetch label" link in the "Return
  Label" column fetches it later.

The labels can be opened again from the bookings table ("Show", "Show both labels") without creating a new shipment.

Each new booking is a new shipment at PostNord. Only the order's newest booking can be edited and sent: earlier ones
are listed under "Past bookings".

### Editing a booking

The newest booking can be edited until it's sent:

* **Additional services** for this shipment
* **Parcels**: each parcel's weight and dimensions. Add a parcel for each package in the shipment.
* **Customs declaration**, for shipments that need one: the currency, the category of the items and a line for each
  kind of item, with its description, quantity, weight, value, HS tariff number and country of origin.
* **Pickup point**, for services where PostNord requires one: the current pickup point and a search to change it.

{% include figure image_path="/assets/images/edit_booking.png" alt="Editing a booking" caption="" %}

### Several orders at once

In the order list, select the orders and choose "Fetch label (PostNord)" in the bulk actions. A booking is created
and sent for each order, as with "Create booking and fetch label", and the labels are combined into one PDF that "Open
labels" opens.

Every run creates a new shipment for each selected order, also for orders that were already sent. Don't use it to
print labels again: open them from the order page instead. Orders of carriers that don't use PostNord get an error in
the window.

![Fetch label in the order list's bulk actions]({{ "/assets/images/bulk_action_menu.png" | relative_url }})

![Fetching labels for several orders]({{ "/assets/images/bulk_labels.png" | relative_url }})

### Shipment list

`Orders > PostNord Shipments` lists every booking. The edit button opens a booking.

{% include figure image_path="/assets/images/shipment_list.png" alt="PostNord shipment list" caption="" %}

### When something fails

The error message on the order page, or in the bulk action's window, says what failed. If it says that the shipment
was created, PostNord has the shipment and its label is saved: do the remaining step by hand instead of creating a new
booking.

"Received by PostNord, label missing" in the bookings table means that PostNord accepted the booking but its label
couldn't be saved. Check the shipment with PostNord before creating a new booking, or it will be sent twice.

More details are in the module's [log files](#basic-settings).

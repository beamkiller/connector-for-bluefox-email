# Checkout opt-in

Switch: **Checkout opt-in** (needs WooCommerce). Settings: [Checkout tab](../settings/checkout.md).

![Newsletter checkbox below the email field on the Checkout block](../assets/images/checkout-optin-block.png)

An **unticked** newsletter checkbox at checkout. It is separate from your terms acceptance. Customers who are already subscribed (confirmed through the plugin, or an existing subscriber) do not see it; customers who unsubscribed since then see it again.

=== "Classic checkout"

    The checkbox appears directly below the billing email field. The text comes from the Checkout tab; a **Privacy policy** link (the URL from the Form tab) is added after it, and the **Small print below** text under it.

    ![Newsletter checkbox and small print below the billing email on the classic checkout](../assets/images/checkout-optin-classic.png){ width="470" }

=== "Checkout block"

    The checkbox is registered as an additional checkout field in the contact information step (see the picture above). The block checkout only supports plain text, so no privacy link is added – mention your privacy policy in the store's checkout terms. The small print is not shown.

## What happens after the order

1. When the order is placed, the consent is saved to the order: `_cfbe_optin` (`yes`), `_cfbe_optin_at` (UTC time), `_cfbe_optin_text` (label + privacy URL) and `_cfbe_optin_ip`. The IP comes from the same source as everywhere else in the plugin (Privacy tab, **Visitor IP address**), not from WooCommerce's geolocation helper.
2. The subscription runs as a background job – the order never waits for bluefox, and bluefox errors never block checkout.
3. From here it works like the form: bluefox sends the confirmation email, and the [welcome coupon](welcome-coupon.md) follows after confirmation if that module is on. An existing bluefox contact is only updated at once (and a paused one reactivated) when a logged-in customer orders with their own account email; otherwise name and tags wait for the confirmation, as described in [How a signup works](index.md#how-a-signup-works).
4. The result is stored as `_cfbe_optin_result` and shown in the order's admin screen below the billing address.

The subscriber name is the billing first and last name (filter: `cfbe_checkout_subscriber_name`). The tag `source-checkout` and the extra tags from the Checkout tab are added.

## My Account

Tick **My Account → Also offer the checkbox on My Account → Account details**. Customers who tick it there are subscribed in the background with the `source-account` tag. This counts as a request by the address owner: an existing contact is updated at once and a paused one is made active again.

## Product lists

Some products are emails themselves: an email course, a 30-day challenge, a workshop with daily tasks. Their buyers should get those emails whether or not they ticked the newsletter checkbox.

On the Checkout tab, **Product lists** has a product picker for every bluefox list. When an order with one of the chosen products is paid (processing or completed), the buyer is added to that list in a background job, with the billing name. Then a bluefox automation on that list (trigger: contact added) sends the emails.

- Use a list just for this product, with double opt-in off, and don't send newsletters to it – these buyers never asked for a newsletter.
- Variations count as their product.
- Each order is handled once (`_cfbe_product_lists_done` holds the lists it was added to).
- A buyer already on the list is left as is – someone who unsubscribed from it is not added again.
- bluefox errors are retried (up to 4 attempts, 10 minutes apart) and logged on the Logs tab.

## Preview

The Checkout tab shows a preview of the label with `{discount}` replaced by the coupon value.

![Checkout tab with text, small print, list, extra tags and preview](../assets/images/settings-checkout.png)

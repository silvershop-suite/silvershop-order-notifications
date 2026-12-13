<%-- The {ItemsTable} composite token: a flat order-line summary over $Order->Items(), rendered with the order
     in scope and injected into the email body by OrderNotificationTokenResolver. Uses the shared
     silvershop-receipt* classes so it matches the shell. Override at the same path to restyle. --%>
<% if $Items %>
<table class="silvershop-receipt" cellpadding="0" cellspacing="0" border="0" role="presentation">
    <thead>
        <tr>
            <th class="silvershop-receipt__cell silvershop-receipt__cell--head silvershop-receipt__cell--left" scope="col"><%t SilverShop\OrderNotifications\Items.PRODUCT "Product" %></th>
            <th class="silvershop-receipt__cell silvershop-receipt__cell--head silvershop-receipt__cell--center" scope="col"><%t SilverShop\OrderNotifications\Items.QTY "Qty" %></th>
            <th class="silvershop-receipt__cell silvershop-receipt__cell--head silvershop-receipt__cell--right" scope="col"><%t SilverShop\OrderNotifications\Items.TOTAL "Total" %></th>
        </tr>
    </thead>
    <tbody>
        <% loop $Items %>
        <tr class="silvershop-receipt__row silvershop-receipt__row--item">
            <td class="silvershop-receipt__cell silvershop-receipt__cell--left">$TableTitle<% if $SubTitle %><br /><span class="silvershop-receipt__subtitle">$SubTitle</span><% end_if %><% loop $OrderNotificationLineDetails %><br /><span class="silvershop-receipt__subtitle">$Text</span><% end_loop %></td>
            <td class="silvershop-receipt__cell silvershop-receipt__cell--center">$Quantity</td>
            <td class="silvershop-receipt__cell silvershop-receipt__cell--right">$Total.Nice</td>
        </tr>
        <% end_loop %>
    </tbody>
</table>
<% end_if %>

<%-- The configurable per-status customer / admin email. Rides the shared shop-email shell
     (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter, core 6.2) so it inherits the flat look and a
     single shell override restyles every shop email at once. $Heading is the token-rendered subject; $Body is
     the token-rendered, merchant-authored HTML body (already escaped for its token values by the resolver),
     injected raw into the card. The tracking block shows only when IncludeTracking is on and a code exists.
     Override this template at the same path to restyle just this email. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="notification" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title">$Heading</h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">$Body.RAW</td>
                        </tr>
                        <% if $TrackingCode %>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <p><strong><%t SilverShop\OrderNotifications\Email.TRACKING "Track your shipment" %></strong><br />
                                <%t SilverShop\OrderNotifications\Email.TRACKING_CODE "Tracking code" %>: $TrackingCode<% if $TrackingUrl %><br /><a href="$TrackingUrl.ATT">$TrackingUrl</a><% end_if %></p>
                            </td>
                        </tr>
                        <% end_if %>
<% include SilverShop\Includes\OrderEmailFooter %>

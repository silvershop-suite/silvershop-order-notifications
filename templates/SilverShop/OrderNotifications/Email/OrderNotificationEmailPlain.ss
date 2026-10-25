<% if $SiteConfig.StoreProfileName %>$SiteConfig.StoreProfileName<% else %>$SiteConfig.Title<% end_if %>

$Heading

$Body.Plain
<% if $TrackingCode %>

<%t SilverShop\OrderNotifications\Email.TRACKING "Track your shipment" %>
<%t SilverShop\OrderNotifications\Email.TRACKING_CODE "Tracking code" %>: $TrackingCode<% if $TrackingUrl %>
$TrackingUrl<% end_if %>
<% end_if %>

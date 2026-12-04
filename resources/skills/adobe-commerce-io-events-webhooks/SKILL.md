---
name: adobe-commerce-io-events-webhooks
description: Set up, extend or debug out-of-process integrations on Adobe Commerce with Adobe I/O Events for Commerce (magento/commerce-eventing), Commerce webhooks (magento/commerce-webhooks), App Builder and API Mesh. Use when the user wants to send Commerce events to an ERP, PIM, OMS or other external system, subscribe to observer or plugin events, add a synchronous webhook (validate the cart, filter payment or shipping methods, check stock or price), choose between a PHP module and App Builder, or troubleshoot events that don't arrive or webhooks that time out. Not for Magento Open Source or Mage-OS.
when: edition:adobe-commerce
---
# Adobe I/O Events and webhooks

## 0. Choose the mechanism
- **Async notification** (order placed → ERP): an I/O Event delivered to an App Builder action, webhook or journal.
- **Sync decision during a request** (block add-to-cart, change shipping methods, validate an address): a `before` webhook with a timeout and a fallback.
- **Admin UI for the app**: the Admin UI SDK. **One GraphQL over several systems**: API Mesh.
- Stay in PHP for core rendering changes, DB-transactional logic and latency-critical catalog work.
- Events need Adobe Commerce 2.4.4+ (bundled from 2.4.6). On Open Source or Mage-OS, stop and propose a message-queue module instead.

## 1. Events
1. Check that the modules are enabled: `Magento_AdobeCommerceEventsClient`, `Magento_AdobeIoEventsClient`, `Magento_AdobeCommerceOutOfProcessExtensibility`.
@if(cloud)
   On Cloud, set `stage.global.ENABLE_EVENTING: true` in `.magento.env.yaml` and commit `app/etc/config.php`.
@endif
2. Connect to Adobe I/O: Stores > Configuration > Adobe Services > Adobe I/O Events (workspace JSON, instance ID), then `{{ magento:events:create-event-provider --label "<label>" --description "<text>" }}`. Never commit credentials.
3. Find the event name with `{{ magento:events:list:all }}` (`observer.<event>` or `plugin.<interface_method>`). Prefer existing `observer.*` events.
4. Subscribe in a module's `etc/io_events.xml`, listing only the fields you need:
   ```xml
   <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
           xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_AdobeCommerceEventsClient:etc/io_events.xsd">
       <event name="observer.sales_order_place_after">
           <fields>
               <field name="increment_id"/>
               <field name="grand_total"/>
           </fields>
       </event>
   </config>
   ```
   Add `<rules>` to filter, for example only orders above a threshold. Or subscribe from the CLI: `{{ magento:events:subscribe observer.sales_order_place_after --fields=increment_id --fields=grand_total }}`.
5. Regenerate with `{{ magento:events:generate:module }}`, then `{{ magento:setup:upgrade }}`.
6. Register the events on the provider in the Adobe Developer Console project and attach the consumer (an App Builder action or a journal).
7. To debug, run `{{ magento:events:info <event> }}`, check that the event queue cron is running, and look in `var/log/system.log` for `AdobeCommerceEventsClient` errors.

## 2. Webhooks
1. Install `magento/commerce-webhooks`.
@if(cloud)
   On Cloud, set `stage.global.ENABLE_WEBHOOKS: true`.
@endif
2. Declare the webhook in `etc/webhooks.xml`:
   ```xml
   <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
           xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_AdobeCommerceWebhooks:etc/webhooks.xsd">
       <method name="observer.checkout_cart_product_add_before" type="before">
           <hooks>
               <batch name="validate">
                   <hook name="stock_check" url="https://<app-url>/stock-check" method="POST"
                         timeout="2000" softTimeout="500" required="true"
                         fallbackErrorMessage="We could not validate stock. Try again.">
                       <fields>
                           <field name="product.sku" source="data.product.sku"/>
                           <field name="qty" source="data.info.qty"/>
                       </fields>
                   </hook>
               </batch>
           </hooks>
       </method>
   </config>
   ```
3. Regenerate with `{{ magento:webhooks:generate:module }}`, then `{{ magento:setup:upgrade }}`. List webhooks with `{{ magento:webhooks:list }}`.
4. The endpoint must answer fast with operation JSON: `{"op":"success"}`, `{"op":"exception","message":"…"}`, or `replace`/`add`/`remove` operations. Agree with the user whether a timeout should fail closed (`required="true"`) or fail open.
5. Verify webhook signatures or use auth headers stored in config. Never hard-code secrets.

## 3. App Builder side
- Scaffold from a Commerce starter kit with `aio app init`. Actions live in `actions/`. Secrets go in `.env`, never committed. Deploy with `aio app deploy`.
- Make handlers idempotent: events can arrive more than once. Log failures, and retry only idempotent work.

## Checklist
- [ ] minimal `fields`, with `rules` where possible (keep PII to a minimum)
- [ ] generated modules regenerated after every subscription or webhook change
- [ ] Cloud flags set and config.php committed
- [ ] timeout and failure behaviour agreed with the user

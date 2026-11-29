<?php

defined('_JEXEC') or die('Restricted access');

/**
 * Zibal payment plugin for HikaShop.
 *
 * Supported range: Joomla 3.9 - 6.x, HikaShop 4.3.0 - 6.8.x, PHP 7.2 - 8.5.
 * Only namespaced Joomla classes available since Joomla 3.8 are used, so the
 * plugin does not depend on the legacy J* class aliases removed by default in
 * Joomla 6. Syntax is kept compatible with PHP 5.4 (HikaShop's own floor).
 */
class plgHikashoppaymentZibal extends hikashopPaymentPlugin
{
    const PLUGIN_VERSION = '1.1.0';

    // Rial (IRR) and Toman (IRT / TOM) only. HikaShop hides the method at
    // checkout for other currencies; isAllowedCurrency() enforces it again
    // server-side at order creation, payment request and callback.
    public $accepted_currencies = [
        'IRR', 'TOM', 'IRT'
    ];
    public $multiple = true;
    public $name = 'zibal';
    public $doc_form = 'zibal';

    public function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);
    }

    public function onBeforeOrderCreate(&$order, &$do)
    {
        if (parent::onBeforeOrderCreate($order, $do) === true) {
            return true;
        }
        if (empty($this->payment_params->merchant)) {
            $this->app->enqueueMessage('Please check your &quot;Zibal&quot; plugin configuration');
            $do = false;
            return;
        }
        if (!$this->isAllowedCurrency()) {
            $this->app->enqueueMessage('درگاه زیبال فقط برای سفارش‌های ریالی و تومانی قابل استفاده است.', 'error');
            $do = false;
        }
    }

    /**
     * True only when the currency loaded for the current order is IRR, IRT or TOM.
     * Unknown currency counts as not allowed (fail closed).
     */
    protected function isAllowedCurrency()
    {
        if (!is_object($this->currency) || empty($this->currency->currency_code)) {
            return false;
        }
        $code = strtoupper(trim((string)$this->currency->currency_code));

        return in_array($code, $this->accepted_currencies, true);
    }

    public function onAfterOrderConfirm(&$order, &$methods, $method_id)
    {
        parent::onAfterOrderConfirm($order, $methods, $method_id);

        // Work from the stored order so the hash computed here is rebuilt from
        // exactly the same values when Zibal sends the customer back.
        $dbOrder = $this->getOrder((int)$order->order_id);
        if (empty($dbOrder) || empty($dbOrder->order_id)) {
            echo '<div class="hikashop_zibal_error">' . htmlspecialchars('سفارش برای پرداخت پیدا نشد.', ENT_QUOTES, 'UTF-8') . '</div>';
            return;
        }
        if (!$this->isAllowedCurrency()) {
            $this->writeToLog('Zibal: payment request refused for order ' . (int)$dbOrder->order_id . ', currency is not IRR/IRT/TOM');
            echo '<div class="hikashop_zibal_error">' . htmlspecialchars('درگاه زیبال فقط برای سفارش‌های ریالی و تومانی قابل استفاده است.', ENT_QUOTES, 'UTF-8') . '</div>';
            return;
        }
        $amount = $this->getAmountRial($dbOrder);
        $hash = $this->buildOrderHash($dbOrder, $amount);
        if ($hash === '') {
            $this->writeToLog('Zibal: Joomla secret is empty, payment request refused for order ' . (int)$dbOrder->order_id);
            echo '<div class="hikashop_zibal_error">' . htmlspecialchars('پیکربندی سایت برای پرداخت کامل نیست. با مدیر فروشگاه تماس بگیرید.', ENT_QUOTES, 'UTF-8') . '</div>';
            return;
        }

        $callbackUrl = HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=' . $this->name . '&tmpl=component&lang=' . $this->locale . $this->url_itemid . '&orderId=' . (int)$dbOrder->order_id . '&zibalHash=' . $hash;
        // Only the order number and the purchased products: no customer data.
        $Description = $this->buildDescription($dbOrder, $order);

        $parameters = [
            'merchant' => $this->payment_params->merchant,
            'amount' => $amount,
            'description' => $Description,
            'callbackUrl' => $callbackUrl
        ];
//        $username = \Joomla\CMS\Factory::getUser()->get('username', 'guest');
//        $parameters['metadata']['mobile']= $username;

        $response = $this->zibalPost('https://gateway.zibal.ir/v1/request', $parameters);

        if ($response['error'] !== '') {
            $this->addOrderNote($dbOrder, 'درخواست پرداخت زیبال ناموفق بود', array_merge(
                array('مبلغ (ریال)' => $amount),
                $this->describeZibalError($response)
            ), $amount);
            echo '<div class="hikashop_zibal_error">' . htmlspecialchars('در حال حاضر امکان اتصال به درگاه پرداخت وجود ندارد. لطفا چند دقیقه دیگر دوباره تلاش کنید.', ENT_QUOTES, 'UTF-8') . '</div>';
            return;
        }

        $result = $response['data'];
        if (isset($result['result']) && (string)$result['result'] === '100' && !empty($result['trackId'])) {
            $trackId = (string)$result['trackId'];
            if (!$this->isValidTrackId($trackId)
                || !$this->storePaymentAttempt($dbOrder, $hash, $amount, $trackId)) {
                $this->writeToLog('Zibal: could not store the payment attempt of order ' . (int)$dbOrder->order_id);
                echo '<div class="hikashop_zibal_error">' . htmlspecialchars('ثبت اطلاعات پرداخت انجام نشد. لطفا دوباره تلاش کنید.', ENT_QUOTES, 'UTF-8') . '</div>';
                return;
            }
            $this->addOrderNote($dbOrder, 'درخواست پرداخت به زیبال ارسال شد', array(
                'trackId' => $trackId,
                'مبلغ (ریال)' => $amount,
            ), $amount);
            $startUrl = 'https://gateway.zibal.ir/start/' . rawurlencode($trackId);
            if (!headers_sent()) {
                header('Location: ' . $startUrl);
            }
            // Joomla answers this page with status 200, so browsers ignore the
            // Location header above: redirect with JavaScript (as HikaShop's own
            // payment plugins do) and keep a link for browsers without JS.
            $safeUrl = htmlspecialchars($startUrl, ENT_QUOTES, 'UTF-8');
            echo '<div class="hikashop_zibal_redirect">در صورت عدم انتقال <a href="' . $safeUrl . '">اینجا</a> کلیک کنید.</div>';
            echo '<script type="text/javascript">window.location.replace(' . json_encode($startUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');</script>';
            return;
        }

        $this->addOrderNote($dbOrder, 'درخواست پرداخت زیبال ناموفق بود', array_merge(
            array('مبلغ (ریال)' => $amount),
            $this->describeZibalError($response)
        ), $amount);
        // Never show Zibal's result code, message or trackId to the customer:
        // the details are in the order history for the shop owner.
        echo '<div class="hikashop_zibal_error">' . htmlspecialchars('امکان ایجاد تراکنش در درگاه پرداخت وجود ندارد. لطفا دوباره تلاش کنید یا با پشتیبانی فروشگاه تماس بگیرید.', ENT_QUOTES, 'UTF-8') . '</div>';
    }

    public function onPaymentNotification(&$statuses)
    {
        $requestOrderId = isset($_REQUEST['orderId']) && is_scalar($_REQUEST['orderId']) ? (int)$_REQUEST['orderId'] : 0;
        if ($requestOrderId <= 0) {
            return false;
        }
        $dbOrder = $this->getOrder($requestOrderId);
        $this->loadPaymentParams($dbOrder);
        if (empty($this->payment_params)) {
            return false;
        }
        $this->loadOrderData($dbOrder);
        if (empty($dbOrder)) {
            echo 'Could not load any order for your notification ' . $requestOrderId;

            return false;
        }
        $order_id = $dbOrder->order_id;

        $url = HIKASHOP_LIVE . 'administrator/index.php?option=com_hikashop&ctrl=order&task=edit&order_id=' . $order_id;

        if (!empty($this->payment_params->return_url))
            $return_url = $this->payment_params->return_url . '/?order_id=' . $order_id;
        else
            $return_url = HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=order&order_id=' . $order_id;

        if (!empty($this->payment_params->cancel_url))
            $cancel_url = $this->payment_params->cancel_url . '/?order_id=' . $order_id;
        else
            $cancel_url = HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=order&order_id=' . $order_id;

        $app = \Joomla\CMS\Factory::getApplication();

        $order_text = "\r\n" . \Joomla\CMS\Language\Text::sprintf('NOTIFICATION_OF_ORDER_ON_WEBSITE', $dbOrder->order_number, HIKASHOP_LIVE);
        $order_text .= "\r\n" . str_replace('<br/>', "\r\n", \Joomla\CMS\Language\Text::sprintf('ACCESS_ORDER_WITH_LINK', $url));
        if ($dbOrder->order_status == $this->payment_params->verified_status) {
            //added to remove some bug for order some times have multi history that ended with
            $app->redirect(\Joomla\CMS\Router\Route::_($return_url, false));
            exit;
        }

        $msg = '';
        $type = 'error';
        $dest_url = $cancel_url;

        // Full binding check BEFORE any call to Zibal or change to the order:
        // the callback must carry the stored hash and one of the stored trackIds,
        // and the hash must still match the order (created|number|amount).
        $trackId = isset($_GET['trackId']) && is_scalar($_GET['trackId']) ? (string)$_GET['trackId'] : '';
        $callbackHash = isset($_GET['zibalHash']) && is_scalar($_GET['zibalHash']) ? (string)$_GET['zibalHash'] : '';
        $amountRial = $this->getAmountRial($dbOrder);
        $bindingError = $this->checkCallbackBinding($dbOrder, $amountRial, $trackId, $callbackHash);
        if ($bindingError !== '') {
            $this->writeToLog('Zibal: callback refused for order ' . (int)$order_id . ' (' . $bindingError . '), order left unchanged');
            $msg = 'اطلاعات بازگشتی از درگاه معتبر نیست. در صورت کسر وجه، با پشتیبانی فروشگاه تماس بگیرید.';
            $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($cancel_url, false), $msg, 'error');
            exit;
        }

        // A status set by hand (or by anything other than this plugin) after the
        // payment request is authoritative: do not verify/capture, do not change
        // it. Only record what Zibal reports, using the read-only inquiry.
        if ($this->isManuallyChanged($dbOrder)) {
            $inquiry = $this->zibalPost('https://gateway.zibal.ir/v1/inquiry', array("merchant" => $this->payment_params->merchant, "trackId" => $trackId));
            $this->addOrderNote($dbOrder, 'وضعیت سفارش پس از درخواست پرداخت به‌صورت دستی به «' . $dbOrder->order_status . '» تغییر کرده است؛ وضعیت دستی معتبر است و پلاگین آن را تغییر نداد (پرداخت تایید/برداشت نشد)', array_merge(
                array('trackId' => $trackId, 'مبلغ سفارش (ریال)' => $amountRial),
                $this->describeInquiry($inquiry)
            ), $amountRial);
            $msg = 'وضعیت سفارش شما توسط فروشگاه تعیین شده است. برای پیگیری با پشتیبانی فروشگاه تماس بگیرید.';
            $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($cancel_url, false), $msg, 'error');
            exit;
        }

        $response = $this->zibalPost('https://gateway.zibal.ir/v1/verify', array("merchant" => $this->payment_params->merchant, "trackId" => $trackId));
        $result = $response['data'];

        if ($response['error'] !== '' || !isset($result['result'])) {
            // Transport failure or unreadable answer: the payment state is unknown.
            // Keep the order untouched so it can be verified/reconciled later.
            $this->writeToLog("Zibal verify could not be completed for order " . (int)$order_id . ": " . $response['error']);
            $this->addOrderNote($dbOrder, 'تایید پرداخت زیبال انجام نشد (وضعیت سفارش تغییر نکرد)', array_merge(
                array('trackId' => $trackId, 'مبلغ سفارش (ریال)' => $amountRial),
                $this->describeZibalError($response)
            ), $amountRial);
            $msg = 'تایید پرداخت با درگاه زیبال انجام نشد. در صورت کسر وجه، با پشتیبانی فروشگاه تماس بگیرید.';
            $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($cancel_url, false), $msg, 'error');
            exit;
        }

        $resultCode = (string)$result['result'];

        if ($resultCode === '201') {
            // "Already verified": ask Zibal for the real state of this trackId and
            // apply exactly what it reports.
            $inquiry = $this->zibalPost('https://gateway.zibal.ir/v1/inquiry', array("merchant" => $this->payment_params->merchant, "trackId" => $trackId));
            $decision = $this->decideFromInquiry($inquiry, $amountRial);
            $lines = array_merge(
                array('trackId' => $trackId, 'مبلغ سفارش (ریال)' => $amountRial, 'نتیجه تایید' => '201 - قبلا تایید شده'),
                $this->describeInquiry($inquiry)
            );
            if ($decision === 'paid') {
                $this->applyPaymentStatus($dbOrder, $this->payment_params->verified_status, $amountRial,
                    $this->formatNote('پرداخت زیبال (کد 201) با استعلام تایید شد', $lines), $order_text, true);
                $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($return_url, false), 'پرداخت شما با موفقیت انجام شد.', 'success');
                exit;
            }
            if ($decision === 'failed') {
                $this->applyPaymentStatus($dbOrder, $this->payment_params->invalid_status, $amountRial,
                    $this->formatNote('پرداخت زیبال (کد 201) طبق استعلام ناموفق است', $lines), $order_text, false);
                $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($cancel_url, false), 'پرداخت شما انجام نشد', 'error');
                exit;
            }
            // Pending, paid-but-unverified, amount mismatch or inquiry failure:
            // nothing safe to apply automatically.
            $this->addOrderNote($dbOrder, 'پرداخت زیبال (کد 201): وضعیت قطعی نیست، وضعیت سفارش تغییر نکرد و بررسی دستی لازم است', $lines, $amountRial);
            $msg = 'پرداخت شما در حال بررسی است. در صورت کسر وجه، با پشتیبانی فروشگاه تماس بگیرید.';
            $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($cancel_url, false), $msg, 'error');
            exit;
        }

        if ($resultCode === '100'
            && (!isset($result['amount']) || !is_numeric($result['amount']) || (int)$result['amount'] !== $amountRial)) {
            // Zibal verified a payment, but not for this order's amount: do not
            // confirm and do not cancel; leave it for manual review.
            $paidAmount = isset($result['amount']) && is_scalar($result['amount']) ? (string)$result['amount'] : 'missing';
            $this->writeToLog('Zibal: verified amount ' . $paidAmount . ' does not match order ' . (int)$order_id . ' amount ' . $amountRial . ' (trackId ' . $trackId . '), order left unchanged');
            $this->addOrderNote($dbOrder, 'مبلغ پرداخت زیبال با سفارش مطابقت ندارد (وضعیت سفارش تغییر نکرد، بررسی دستی لازم است)', array_merge(
                array('مبلغ سفارش (ریال)' => $amountRial),
                $this->describePayment($trackId, $result)
            ), $amountRial);
            $msg = 'مبلغ پرداخت‌شده با مبلغ سفارش مطابقت ندارد. لطفا با پشتیبانی فروشگاه تماس بگیرید.';
            $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($cancel_url, false), $msg, 'error');
            exit;
        }

        if ($resultCode === '100') {
            $this->applyPaymentStatus($dbOrder, $this->payment_params->verified_status, $amountRial,
                $this->formatNote('پرداخت موفق زیبال', $this->describePayment($trackId, $result)), $order_text, true);
            $msg = 'پرداخت شما با موفقیت انجام شد.';
            $type = 'success';
            $dest_url = $return_url;
        } else {
            $failText = \Joomla\CMS\Language\Text::sprintf('CHECK_DOCUMENTATION', HIKASHOP_HELPURL . 'payment-zibal-error#verify') . "\r\n\r\n" . $order_text;
            $this->applyPaymentStatus($dbOrder, $this->payment_params->invalid_status, $amountRial,
                $this->formatNote('پرداخت زیبال ناموفق بود', array_merge(
                    array('trackId' => $trackId, 'مبلغ سفارش (ریال)' => $amountRial),
                    $this->describeZibalError($response)
                )), $failText, false);
            $msg = 'پرداخت شما انجام نشد';
            $dest_url = $cancel_url;
        }

        $this->redirectWithMessage(\Joomla\CMS\Router\Route::_($dest_url, false), $msg, $type);
        exit;
    }

    /**
     * Show a message and redirect, on every Joomla version: Joomla 4+ removed
     * the message arguments of redirect() (its 2nd argument is now the HTTP
     * status code), so the message is queued first.
     */
    protected function redirectWithMessage($url, $msg, $type)
    {
        $app = \Joomla\CMS\Factory::getApplication();
        if ($msg !== '') {
            $app->enqueueMessage($msg, $type);
        }
        $app->redirect($url);
    }

    /**
     * POST a JSON body to Zibal.
     *
     * @return array ['error' => string ('' on success), 'data' => array|null]
     */
    protected function zibalPost($url, $parameters)
    {
        $jsonData = json_encode($parameters);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_USERAGENT, $this->getUserAgent());
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // Never wait more than 30 seconds for Zibal (connection included).
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Content-Length: ' . strlen($jsonData)
        ));
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            // No-op since PHP 8.0 and deprecated in PHP 8.5.
            curl_close($ch);
        }

        $out = array(
            'error' => '',
            'errno' => $errno,
            'http_code' => $httpCode,
            'raw' => is_string($raw) ? $raw : '',
            'data' => null,
        );
        if ($err !== '' || $errno !== 0) {
            $out['error'] = $err !== '' ? $err : 'cURL error ' . $errno;
            return $out;
        }
        $data = $out['raw'] !== '' ? json_decode($out['raw'], true) : null;
        if (!is_array($data)) {
            $out['error'] = 'invalid response from Zibal (HTTP ' . $httpCode . ')';
            return $out;
        }
        $out['data'] = $data;

        return $out;
    }

    /**
     * Description sent to Zibal: "سفارش شماره N | محصولات: name ×qty، ...".
     * Products are read from the order's own product rows (same table in
     * HikaShop 4.3 and 6.8); the in-memory cart is only a fallback.
     */
    protected function buildDescription($dbOrder, $order)
    {
        $items = array();
        try {
            $db = \Joomla\CMS\Factory::getDbo();
            $db->setQuery('SELECT order_product_name, order_product_quantity FROM ' . hikashop_table('order_product')
                . ' WHERE order_id = ' . (int)$dbOrder->order_id . ' ORDER BY order_product_id ASC');
            $rows = $db->loadObjectList();
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $items[] = array(isset($row->order_product_name) ? $row->order_product_name : '', isset($row->order_product_quantity) ? $row->order_product_quantity : 0);
                }
            }
        } catch (Exception $e) {
            $items = array();
        }
        if (empty($items) && !empty($order->cart->products) && is_array($order->cart->products)) {
            foreach ($order->cart->products as $p) {
                if (!is_object($p)) {
                    continue;
                }
                $name = isset($p->order_product_name) ? $p->order_product_name : (isset($p->product_name) ? $p->product_name : '');
                $qty = isset($p->order_product_quantity) ? $p->order_product_quantity : (isset($p->cart_product_quantity) ? $p->cart_product_quantity : 0);
                $items[] = array($name, $qty);
            }
        }

        $products = array();
        foreach ($items as $item) {
            $qty = (int)$item[1];
            $name = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$item[0]), ENT_QUOTES, 'UTF-8')));
            if ($qty <= 0 || $name === '') {
                continue;
            }
            $products[] = $name . ' ×' . $qty;
        }

        $text = 'سفارش شماره ' . (string)$dbOrder->order_number;
        if (!empty($products)) {
            $text .= ' | محصولات: ' . implode('، ', $products);
        }

        $max = 450;
        if (function_exists('mb_strlen')) {
            if (mb_strlen($text, 'UTF-8') > $max) {
                $text = mb_substr($text, 0, $max - 1, 'UTF-8') . '…';
            }
        } elseif (strlen($text) > $max) {
            // Without mbstring, cut on a UTF-8 character boundary.
            $text = preg_replace('/^(.{0,' . ($max - 3) . '})(?:.*)$/su', '$1', $text) . '…';
        }

        return $text;
    }

    protected function isTestMerchant()
    {
        return isset($this->payment_params->merchant) && trim((string)$this->payment_params->merchant) === 'zibal';
    }

    /**
     * Build the HTML stored in history_data. Every value is escaped here because
     * HikaShop 4.3.0 prints history_data in the back end without filtering.
     */
    protected function formatNote($title, array $lines)
    {
        $parts = array();
        if ($this->isTestMerchant()) {
            $parts[] = '<strong>' . htmlspecialchars('[درگاه تستی زیبال - merchant: zibal - پرداخت واقعی انجام نشده]', ENT_QUOTES, 'UTF-8') . '</strong>';
        }
        $parts[] = '<strong>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong>';
        foreach ($lines as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $parts[] = htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') . ': ' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        }

        return implode('<br/>', $parts);
    }

    /**
     * Add a line to the order history without changing the order status,
     * sending emails or triggering order events.
     */
    protected function addOrderNote($dbOrder, $title, array $lines, $amount = '')
    {
        return $this->addOrderNoteHtml($dbOrder, $this->formatNote($title, $lines), $amount);
    }

    /**
     * Same as addOrderNote() with an already escaped/formatted HTML body.
     */
    protected function addOrderNoteHtml($dbOrder, $html, $amount = '')
    {
        try {
            $record = new stdClass();
            $record->order_id = (int)$dbOrder->order_id;
            $record->order_status = $dbOrder->order_status;
            $record->history = new stdClass();
            $record->history->history_reason = 'Zibal';
            $record->history->history_type = 'payment';
            $record->history->history_payment_method = $this->name;
            $record->history->history_notified = 0;
            $record->history->history_amount = (string)$amount;
            $record->history->history_data = $html;
            $historyClass = hikashop_get('class.history');
            if (is_object($historyClass) && method_exists($historyClass, 'addRecord')) {
                return (bool)$historyClass->addRecord($record);
            }
        } catch (Exception $e) {
            $this->writeToLog('Zibal: could not add order history for order ' . (int)$dbOrder->order_id . ': ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Details of an error answer, as precise as possible: the exact cURL error,
     * the HTTP status, Zibal's result code and message, and the raw body when
     * it could not be read.
     */
    protected function describeZibalError(array $response)
    {
        $lines = array();
        $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : null;
        $errno = isset($response['errno']) ? (int)$response['errno'] : 0;
        if ($errno !== 0 || ($data === null && !empty($response['error']))) {
            $lines['خطای cURL'] = $response['error'] . ($errno !== 0 ? ' (errno ' . $errno . ')' : '');
        }
        if (!empty($response['http_code'])) {
            $lines['کد HTTP'] = (int)$response['http_code'];
        }
        if ($data !== null) {
            if (isset($data['result']) && is_scalar($data['result'])) {
                $lines['کد نتیجه زیبال'] = $data['result'] . ' - ' . $this->getStatusMessage($data['result']);
            }
            if (isset($data['message']) && is_scalar($data['message'])) {
                $lines['پیام زیبال'] = (string)$data['message'];
            }
            if (isset($data['status']) && is_scalar($data['status'])) {
                $lines['وضعیت تراکنش زیبال'] = (string)$data['status'];
            }
        } elseif (isset($response['raw']) && $response['raw'] !== '') {
            $lines['پاسخ خام زیبال'] = function_exists('mb_substr') ? mb_substr($response['raw'], 0, 500) : substr($response['raw'], 0, 500);
        }

        return $lines;
    }

    /**
     * Payment details from a verify answer. The card number is the masked one
     * Zibal returns (e.g. 62741****44); anything else is dropped.
     */
    protected function describePayment($trackId, array $result)
    {
        $field = function ($key, $pattern) use ($result) {
            if (!isset($result[$key]) || !is_scalar($result[$key])) {
                return '';
            }
            $value = trim((string)$result[$key]);
            return preg_match($pattern, $value) ? $value : '';
        };

        return array(
            'مبلغ پرداخت‌شده (ریال)' => $field('amount', '/^[0-9]{1,20}$/'),
            'trackId' => $trackId,
            // Always shown: "-" when Zibal sends nothing usable (the sandbox
            // returns "-" / null), so the line is never silently missing.
            'شماره کارت' => ($card = $field('cardNumber', '/^[0-9*]{4,24}$/')) !== '' ? $card : '-',
            'شماره مرجع (refNumber)' => ($ref = $field('refNumber', '/^[0-9]{1,30}$/')) !== '' ? $ref : '-',
            'زمان پرداخت' => $field('paidAt', '/^[0-9T:.\- +]{8,40}$/'),
            'وضعیت تراکنش زیبال' => $field('status', '/^-?[0-9]{1,4}$/'),
        );
    }

    /**
     * Amount of the order in rial, computed only from stored order data so the
     * request and the callback always get the same integer.
     */
    protected function getAmountRial($dbOrder)
    {
        $digits = 0;
        if (is_object($this->currency) && isset($this->currency->currency_locale['int_frac_digits'])) {
            $digits = (int)$this->currency->currency_locale['int_frac_digits'];
        }
        $amount = round((float)$dbOrder->order_full_price, $digits);
        $code = is_object($this->currency) && isset($this->currency->currency_code) ? $this->currency->currency_code : '';
        if ($code == 'IRT' || $code == 'TOM') {
            return (int)$amount * 10;
        }

        return (int)$amount;
    }

    /**
     * HMAC-SHA256 of "created_on|order_number|amount_rial", keyed with the
     * Joomla site secret so it cannot be computed by a visitor.
     * Returns '' when no secret is available (callers must then refuse).
     */
    protected function buildOrderHash($dbOrder, $amountRial)
    {
        $secret = (string)\Joomla\CMS\Factory::getApplication()->get('secret', '');
        if ($secret === '') {
            return '';
        }
        $payload = (int)$dbOrder->order_created . '|' . (string)$dbOrder->order_number . '|' . (int)$amountRial;

        return hash_hmac('sha256', $payload, $secret);
    }

    protected function isValidTrackId($trackId)
    {
        return is_string($trackId) && preg_match('/^[0-9]{1,30}$/', $trackId) === 1;
    }

    /**
     * order_payment_params of an order as an object (HikaShop 6.x returns it
     * unserialized, older releases may return the raw string).
     */
    protected function getStoredPaymentParams($dbOrder)
    {
        $params = isset($dbOrder->order_payment_params) ? $dbOrder->order_payment_params : null;
        if (is_string($params) && $params !== '') {
            $params = hikashop_unserialize($params);
        }
        if (!is_object($params)) {
            $params = new stdClass();
        }

        return $params;
    }

    /**
     * Save the hash, the amount and the new trackId on the order.
     * Every attempt is kept (last 10) because HikaShop calls
     * onAfterOrderConfirm again when the payment page is reloaded or the
     * customer uses "Pay now" later, which creates a new Zibal trackId.
     * Only the order_payment_params column is written: no history entry, no
     * email, no order events.
     */
    protected function storePaymentAttempt($dbOrder, $hash, $amountRial, $trackId)
    {
        $params = $this->getStoredPaymentParams($dbOrder);
        $trackIds = (isset($params->zibal_track_ids) && is_array($params->zibal_track_ids)) ? $params->zibal_track_ids : array();
        if (!isset($params->zibal_hash) || $params->zibal_hash !== $hash) {
            // Order data changed since the previous attempts: they no longer apply.
            $trackIds = array();
        }
        $trackIds[] = $trackId;
        $trackIds = array_slice(array_values(array_unique($trackIds)), -10);

        $params->zibal_hash = $hash;
        $params->zibal_amount_rial = (int)$amountRial;
        $params->zibal_track_id = $trackId;
        $params->zibal_track_ids = $trackIds;
        // Status of the order when the customer was sent to Zibal: any later
        // status not set by this plugin is a manual change (see isManuallyChanged).
        $params->zibal_request_status = (string)$dbOrder->order_status;

        if (!$this->writePaymentParams((int)$dbOrder->order_id, $params)) {
            return false;
        }
        $dbOrder->order_payment_params = $params;

        return true;
    }

    /**
     * Write order_payment_params only (no history entry, no email, no events).
     */
    protected function writePaymentParams($orderId, $params)
    {
        try {
            $db = \Joomla\CMS\Factory::getDbo();
            $db->setQuery('UPDATE ' . hikashop_table('order')
                . ' SET order_payment_params = ' . $db->quote(serialize($params))
                . ' WHERE order_id = ' . (int)$orderId);
            $ok = $db->execute();
        } catch (Exception $e) {
            return false;
        }

        return $ok !== false;
    }

    /**
     * True when the order status is neither the status it had when the customer
     * was sent to Zibal nor the last status this plugin set: someone changed it
     * by hand (HikaShop records that change in the order history itself), and
     * that manual status must win.
     */
    protected function isManuallyChanged($dbOrder)
    {
        $params = $this->getStoredPaymentParams($dbOrder);
        $known = array();
        foreach (array('zibal_request_status', 'zibal_plugin_status') as $key) {
            if (isset($params->$key) && is_string($params->$key) && $params->$key !== '') {
                $known[] = $params->$key;
            }
        }
        if (empty($known)) {
            // Attempt stored by an older version of the plugin: nothing to compare.
            return false;
        }

        return !in_array((string)$dbOrder->order_status, $known, true);
    }

    /**
     * Change the order status for a payment result, re-reading the order first:
     * - already in that status (e.g. a concurrent callback won): only a note;
     * - changed by hand meanwhile: manual status wins, only a note;
     * - otherwise modifyOrder(), then remember the status the plugin set.
     */
    protected function applyPaymentStatus($dbOrder, $status, $amountRial, $historyHtml, $orderText, $success)
    {
        $fresh = $this->getOrder((int)$dbOrder->order_id);
        if (empty($fresh) || empty($fresh->order_id)) {
            return false;
        }
        if ((string)$fresh->order_status === (string)$status) {
            $this->addOrderNoteHtml($fresh, $historyHtml . '<br/>' . htmlspecialchars('سفارش از قبل در وضعیت «' . $status . '» بود؛ تغییری لازم نبود.', ENT_QUOTES, 'UTF-8'), $amountRial);
            return true;
        }
        if ($this->isManuallyChanged($fresh)) {
            $this->addOrderNoteHtml($fresh, $historyHtml . '<br/>' . htmlspecialchars('وضعیت سفارش به‌صورت دستی به «' . $fresh->order_status . '» تغییر کرده است؛ وضعیت دستی معتبر است و پلاگین آن را به «' . $status . '» تغییر نداد.', ENT_QUOTES, 'UTF-8'), $amountRial);
            return false;
        }

        $history = new stdClass();
        $history->notified = 0;
        $history->amount = $amountRial;
        $history->data = $historyHtml;
        $config = &hikashop_config();
        if ($config->get('order_confirmed_status', 'confirmed') == $status) {
            $history->notified = 1;
        }

        $email = new stdClass();
        $email->subject = \Joomla\CMS\Language\Text::sprintf('PAYMENT_NOTIFICATION_FOR_ORDER', 'Zibal', $status, $fresh->order_number);
        $email->body = str_replace('<br/>', "\r\n", \Joomla\CMS\Language\Text::sprintf('PAYMENT_NOTIFICATION_STATUS', 'Zibal', $status)) . ' ' . \Joomla\CMS\Language\Text::sprintf('ORDER_STATUS_CHANGED', $status) . "\r\n\r\n" . $orderText;

        if ($success) {
            $cartClass = hikashop_get('class.cart');
            $cartClass->cleanCartFromSession();
        }
        $orderId = (int)$fresh->order_id;
        $this->modifyOrder($orderId, $status, $history, $email);

        // Remember what the plugin actually set (HikaShop 6.8 may keep a paid
        // status instead), so it is not mistaken for a manual change later.
        $after = $this->getOrder($orderId);
        if (!empty($after) && !empty($after->order_id)) {
            $params = $this->getStoredPaymentParams($after);
            $params->zibal_plugin_status = (string)$after->order_status;
            $this->writePaymentParams($orderId, $params);
        }

        return true;
    }

    /**
     * Map an inquiry answer to 'paid', 'failed' or 'unknown'.
     * Only status 1 (paid and verified) with the exact order amount is 'paid';
     * pending (-1), internal error (-2), paid-not-verified (2), unreadable
     * answers and amount mismatches are 'unknown' (left for manual review).
     */
    protected function decideFromInquiry(array $inquiry, $amountRial)
    {
        $data = isset($inquiry['data']) && is_array($inquiry['data']) ? $inquiry['data'] : null;
        if ($inquiry['error'] !== '' || $data === null || !isset($data['result']) || (string)$data['result'] !== '100'
            || !isset($data['status']) || !is_numeric($data['status'])) {
            return 'unknown';
        }
        $status = (int)$data['status'];
        if ($status === 1) {
            return (isset($data['amount']) && is_numeric($data['amount']) && (int)$data['amount'] === (int)$amountRial) ? 'paid' : 'unknown';
        }
        if (in_array($status, array(3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 16, 18, 21), true)) {
            return 'failed';
        }

        return 'unknown';
    }

    protected function zibalStatusText($status)
    {
        $texts = array(
            '-1' => 'در انتظار پرداخت',
            '-2' => 'خطای داخلی',
            '1' => 'پرداخت شده - تاییدشده',
            '2' => 'پرداخت شده - تاییدنشده',
            '3' => 'لغوشده توسط کاربر',
            '4' => 'شماره کارت نامعتبر می‌باشد',
            '5' => 'موجودی حساب کافی نمی‌باشد',
            '6' => 'رمز واردشده اشتباه می‌باشد',
            '7' => 'تعداد درخواست‌ها بیش از حد مجاز می‌باشد',
            '8' => 'تعداد پرداخت اینترنتی روزانه بیش از حد مجاز می‌باشد',
            '9' => 'مبلغ پرداخت اینترنتی روزانه بیش از حد مجاز می‌باشد',
            '10' => 'صادرکننده‌ی کارت نامعتبر می‌باشد',
            '11' => 'خطای سوییچ',
            '12' => 'کارت قابل دسترسی نمی‌باشد',
            '15' => 'تراکنش استرداد شده',
            '16' => 'تراکنش در حال استرداد',
            '18' => 'تراکنش ریورس شده',
            '21' => 'پذیرنده نامعتبر است',
        );
        $key = (string)$status;

        return isset($texts[$key]) ? $texts[$key] : 'وضعیت نامشخص';
    }

    /**
     * History lines for an inquiry answer (or its error).
     */
    protected function describeInquiry(array $inquiry)
    {
        $data = isset($inquiry['data']) && is_array($inquiry['data']) ? $inquiry['data'] : null;
        if ($inquiry['error'] !== '' || $data === null) {
            $lines = array('استعلام' => 'انجام نشد');
            foreach ($this->describeZibalError($inquiry) as $k => $v) {
                $lines['استعلام - ' . $k] = $v;
            }
            return $lines;
        }
        $lines = array();
        if (isset($data['result']) && is_scalar($data['result'])) {
            $lines['نتیجه استعلام'] = $data['result'] . ' - ' . ((string)$data['result'] === '100' ? 'گزارش ایجاد شد' : $this->getStatusMessage($data['result']));
        }
        if (isset($data['message']) && is_scalar($data['message'])) {
            $lines['پیام استعلام'] = (string)$data['message'];
        }
        if (isset($data['status']) && is_numeric($data['status'])) {
            $lines['وضعیت زیبال'] = (int)$data['status'] . ' - ' . $this->zibalStatusText((int)$data['status']);
        }
        $payment = $this->describePayment('', $data);
        unset($payment['trackId'], $payment['وضعیت تراکنش زیبال']);
        if (isset($data['verifiedAt']) && is_scalar($data['verifiedAt']) && preg_match('/^[0-9T:.\- +]{8,40}$/', (string)$data['verifiedAt'])) {
            $payment['زمان تایید'] = (string)$data['verifiedAt'];
        }

        return array_merge($lines, $payment);
    }

    /**
     * Returns '' when the callback belongs to this order, otherwise the reason
     * (for the log only; never shown to the visitor).
     */
    protected function checkCallbackBinding($dbOrder, $amountRial, $trackId, $callbackHash)
    {
        if (!$this->isAllowedCurrency()) {
            return 'order currency is not IRR/IRT/TOM';
        }
        if (!$this->isValidTrackId($trackId)) {
            return 'missing or malformed trackId';
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $callbackHash)) {
            return 'missing or malformed hash';
        }
        $params = $this->getStoredPaymentParams($dbOrder);
        if (empty($params->zibal_hash) || !is_string($params->zibal_hash)) {
            return 'no payment attempt stored on the order';
        }
        $expected = $this->buildOrderHash($dbOrder, $amountRial);
        if ($expected === '') {
            return 'site secret unavailable';
        }
        if (!hash_equals($params->zibal_hash, $expected)) {
            return 'order created/number/amount changed since the payment request';
        }
        if (!hash_equals($params->zibal_hash, $callbackHash)) {
            return 'hash in callback does not match';
        }
        $trackIds = (isset($params->zibal_track_ids) && is_array($params->zibal_track_ids)) ? $params->zibal_track_ids : array();
        if (!in_array($trackId, $trackIds, true)) {
            return 'trackId ' . $trackId . ' was not issued for this order';
        }

        return '';
    }

    /**
     * User-Agent sent to Zibal so requests from this plugin can be identified,
     * e.g. "ZibalHikaShop/1.1.0 (HikaShop/6.8.3; Joomla/5.4.10; PHP/8.3.37)".
     * Only software versions are sent: no domain, merchant or customer data.
     */
    public function getUserAgent()
    {
        $hikashopVersion = 'unknown';
        if (function_exists('hikashop_config')) {
            $config = hikashop_config();
            if (is_object($config)) {
                $hikashopVersion = (string)$config->get('version', 'unknown');
            }
        }
        $joomlaVersion = defined('JVERSION') ? JVERSION : 'unknown';

        $ua = 'ZibalHikaShop/' . self::PLUGIN_VERSION
            . ' (HikaShop/' . $hikashopVersion
            . '; Joomla/' . $joomlaVersion
            . '; PHP/' . PHP_VERSION . ')';

        // Never let a stored value inject header lines.
        return preg_replace('/[^\x20-\x7E]/', '', $ua);
    }

    public function getStatusMessage($result)
    {
        $result = (string)$result;
        $resultCode = [
            '102'  => 'merchant یافت نشد',
            '103'  => 'merchant غیرفعال',
            '104'  => 'merchant نامعتبر',
            '201'  => 'قبلا تایید شده',
            '105' => 'amount بایستی بزرگتر از 1,000 ریال باشد',
            '106' => 'callbackUrl نامعتبر می‌باشد. (شروع با http و یا https)',
            '113' => 'amount مبلغ تراکنش از سقف میزان تراکنش بیشتر است.',
            '202' => 'سفارش پرداخت نشده یا ناموفق بوده است',
            '203' => 'trackId نامعتبر می‌باشد',
            '100' => 'عملیات با موفقیت انجام شده است',
        ];
        if (isset($resultCode[$result])) {
            return $resultCode[$result];
        }

        return 'خطای نامشخص. کد خطا: ' . $result;
    }

    public function onPaymentConfiguration(&$element)
    {
        parent::onPaymentConfiguration($element);
    }

    public function onPaymentConfigurationSave(&$element)
    {
        return true;
    }

    public function getPaymentDefaultValues(&$element)
    {
        $element->payment_name = 'درگاه پرداخت زیبال';
        $element->payment_description = '';
        $element->payment_images = '';

        $element->payment_params->invalid_status = 'cancelled';
        $element->payment_params->pending_status = 'created';
        $element->payment_params->verified_status = 'confirmed';
    }

    //need to help in programing
    public function mjtTruncate($string, $length = 480, $append = "&hellip;")
    {
        $string = trim($string);

        if (strlen($string) > $length) {
            $string = wordwrap($string, $length);
            $string = explode("\n", $string, 2);
            $string = $string[0] . $append;
        }

        return $string;
    }

}

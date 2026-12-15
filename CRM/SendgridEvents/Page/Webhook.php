<?php

/**
 * Endpoint of the SendGrid Event Webhook: civicrm/sendgrid/webhook.
 *
 * Public route: the request is authenticated by the SendGrid signature
 * and/or the token in the URL (see Civi\SendgridEvents\Receiver).
 */
class CRM_SendgridEvents_Page_Webhook extends CRM_Core_Page {

  public function run() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
      $this->respond(405, ['error' => 'POST only.'], ['Allow' => 'POST']);
    }

    try {
      [$code, $data] = (new \Civi\SendgridEvents\Receiver())->receive(
        (string) file_get_contents('php://input'),
        self::requestHeaders(),
        $_GET
      );
    }
    catch (\Throwable $e) {
      \Civi::log('sendgrid_events')->error('SendGrid webhook failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
      // 5xx: SendGrid will retry later.
      [$code, $data] = [500, ['error' => 'Internal error.']];
    }
    $this->respond($code, $data);
  }

  /**
   * Send a JSON response and stop.
   */
  protected function respond(int $code, array $data, array $headers = []): void {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    foreach ($headers as $name => $value) {
      header("$name: $value");
    }
    echo json_encode($data);
    CRM_Utils_System::civiExit();
  }

  /**
   * Request headers, also where getallheaders() does not exist (PHP-FPM < 7.3).
   */
  protected static function requestHeaders(): array {
    if (function_exists('getallheaders')) {
      $headers = getallheaders();
      if (is_array($headers)) {
        return $headers;
      }
    }
    $headers = [];
    foreach ($_SERVER as $key => $value) {
      if (str_starts_with($key, 'HTTP_')) {
        $headers[str_replace('_', '-', substr($key, 5))] = $value;
      }
    }
    return $headers;
  }

}

<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class IaeSoapService
{
    private string $endpoint;
    private string $teamId;

    public function __construct()
    {
        $baseUrl        = env('CENTRAL_SERVER_URL', 'https://iae-sso.virtualfri.id');
        $this->endpoint = env('SOAP_AUDIT_URL', "{$baseUrl}/soap/v1/audit");
        $this->teamId   = env('CENTRAL_TEAM_API_KEY', 'TEAM-11');
    }

    public function sendAudit(string $token, string $activityName, array $logData): string
    {
        $logJson  = json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $soapXml  = $this->buildSoapEnvelope($activityName, $logJson);

        Log::info('[IAE-SOAP] Mengirim audit', [
            'activity' => $activityName,
            'team_id'  => $this->teamId,
        ]);

        Log::debug('[IAE-SOAP] Request XML', ['xml' => $soapXml]);

        $response = Http::withToken($token)
            ->withHeaders(['Content-Type' => 'text/xml; charset=UTF-8'])
            ->withBody($soapXml, 'text/xml')
            ->post($this->endpoint);

        Log::debug('[IAE-SOAP] Response', [
            'status'  => $response->status(),
            'headers' => $response->headers(),
            'body'    => $response->body(),
        ]);

        if ($response->failed()) {
            Log::error('[IAE-SOAP] Audit gagal', [
                'status'   => $response->status(),
                'response' => $response->body(),
            ]);
            throw new \RuntimeException('IAE SOAP audit failed: ' . $response->body());
        }

        $receiptNumber = $this->parseReceiptNumber($response->body());

        Log::info('[IAE-SOAP] Audit berhasil', ['receipt' => $receiptNumber]);

        AuditLog::create([
            'team_id'        => $this->teamId,
            'activity_name'  => $activityName,
            'log_content'    => $logJson,
            'receipt_number' => $receiptNumber,
            'status'         => 'SUCCESS',
        ]);

        return $receiptNumber;
    }

    private function buildSoapEnvelope(string $activityName, string $logJson): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<soap:Envelope
    xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"
    xmlns:iae="http://iae.central/audit">
  <soap:Body>
    <iae:AuditRequest>
      <iae:TeamID>{$this->teamId}</iae:TeamID>
      <iae:ActivityName>{$activityName}</iae:ActivityName>
      <iae:LogContent><![CDATA[{$logJson}]]></iae:LogContent>
    </iae:AuditRequest>
  </soap:Body>
</soap:Envelope>
XML;
    }


    private function parseReceiptNumber(string $xmlBody): string
    {
        try {
            $xml = simplexml_load_string($xmlBody);
            if ($xml) {
                $xml->registerXPathNamespace('iae', 'http://iae.central/audit');
                $nodes = $xml->xpath('//iae:ReceiptNumber');
                if (!empty($nodes)) {
                    return (string) $nodes[0];
                }
            }
        } catch (\Exception $e) {
            Log::warning('[IAE-SOAP] SimpleXML parse gagal, fallback ke strip namespace');
        }

        try {
            $cleaned = preg_replace('/(<\/?)(\w+):/', '$1', $xmlBody);
            $xml     = simplexml_load_string($cleaned);
            if ($xml) {
                $nodes = $xml->xpath('//ReceiptNumber');
                if (!empty($nodes)) {
                    return (string) $nodes[0];
                }
            }
        } catch (\Exception $e) {
            Log::warning('[IAE-SOAP] Fallback parse juga gagal, pakai regex');
        }

        preg_match('/<[^:>]*:?ReceiptNumber[^>]*>(IAE-LOG-[^<]+)</', $xmlBody, $matches);

        return $matches[1] ?? 'RECEIPT-UNKNOWN-' . time();
    }
}
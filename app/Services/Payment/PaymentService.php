<?php

namespace App\Services\Payment;

use Illuminate\Support\Str;

class PaymentService
{
    public static function configured(): bool
    {
        return config('services.skipcash.key_id') && config('services.skipcash.secret');
    }

    public static function payment($amount)
    {
        $sanboxURL = "https://skipcashtest.azurewebsites.net/api/v1/payments";
        $productionURL = "https://api.skipcash.app/api/v1/payments";

        $myuuid = (string) Str::uuid();
        $secretkey = config('services.skipcash.secret');
        $data = [
            'Uid' => $myuuid,
            'KeyId' => config('services.skipcash.key_id'),
            'Amount' => strval($amount),
            'FirstName' => auth()->user()->name,
            'LastName' => auth()->user()->name,
            'Phone' => '+976' . auth()->user()->phone,
            'Email' => "achouak@skipcash.com",
            'TransactionId' => "005"
        ];

        $data_string = json_encode($data);
        $resultheader = "Uid=" . $data['Uid'] . ',KeyId=' . $data['KeyId'] . ',Amount=' . $data['Amount'] . ',FirstName=' . $data['FirstName'] . ',LastName=' . $data['LastName'] . ',Phone=' . $data['Phone'] . ',Email=' . $data['Email'] . ',TransactionId=' . $data['TransactionId'];
        $s = hash_hmac('sha256', $resultheader, $secretkey, true);
        $authorisationheader = base64_encode($s);

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $productionURL,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "POST",
            CURLOPT_POSTFIELDS => $data_string,
            CURLOPT_HTTPHEADER => [
                'Content-Type:application/json', 'Authorization:' . $authorisationheader
            ],
        ]);

        $response = curl_exec($curl);
        curl_close($curl);

        $responseData = json_decode($response, true);

        $formattedResponse = [
            'resultObj' => $responseData['resultObj'],
            'returnCode' => $responseData['returnCode'],
            'errorCode' => $responseData['errorCode'],
            'errorMessage' => $responseData['errorMessage'],
            'error' => $responseData['error'],
            'validationErrors' => $responseData['validationErrors'],
            'hasError' => $responseData['hasError'],
            'hasValidationError' => $responseData['hasValidationError']
        ];

        return $formattedResponse;
    }
}

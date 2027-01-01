<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TwilioVoiceController
{
    /**
     * Handle incoming voice calls from Twilio.
     */
    public function handleIncoming(Request $request): Response
    {
        $response = <<<TWIML
<?xml version="1.0" encoding="UTF-8"?>
<Response>
    <Say voice="Polly.Zeina" language="ar-EG">مرحباً، أهلاً بك في ابعاد الرؤية .</Say>
</Response>
TWIML;

        return response($response, 200, ['Content-Type' => 'text/xml']);
    }
}

<?php
/**
 * SMTP Email Sender
 * Uses SMTP without requiring Composer
 * Supports Gmail and other SMTP servers
 */

class SMTPMailer {
    private $smtp_host;
    private $smtp_port;
    private $smtp_user;
    private $smtp_password;
    private $from_email;
    private $from_name;
    
    public function __construct($smtp_host = 'smtp.gmail.com', $smtp_port = 587, $smtp_user = '', $smtp_password = '', $from_email = '', $from_name = 'Support') {
        $this->smtp_host = $smtp_host;
        $this->smtp_port = $smtp_port;
        $this->smtp_user = $smtp_user;
        $this->smtp_password = $smtp_password;
        $this->from_email = $from_email ?: $smtp_user;
        $this->from_name = $from_name;
    }

    /**
     * Send generic HTML email (for password reset, etc.)
     */
    public function sendGenericEmail($to_email, $subject, $html_body) {
        // Validate email
        if (!filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
            error_log('Invalid email address: ' . $to_email);
            return false;
        }

        // Always use SMTP if credentials are configured
        if (!empty($this->smtp_user) && !empty($this->smtp_password)) {
            error_log('✓ Using SMTP for generic email to: ' . $to_email);
            return $this->sendGenericViaSMTP($to_email, $subject, $html_body);
        }

        // Fallback to local mail()
        error_log('⚠ SMTP not configured, falling back to local mail()');
        return $this->sendGenericViaLocalMail($to_email, $subject, $html_body);
    }

    /**
     * Send generic email via local mail()
     */
    private function sendGenericViaLocalMail($to_email, $subject, $html_body) {
        $headers = "From: " . $this->from_name . " <" . $this->from_email . ">\r\n";
        $headers .= "Reply-To: " . $this->from_email . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";

        $result = mail($to_email, $subject, $html_body, $headers);

        if ($result) {
            error_log('✓ Email sent via mail() to: ' . $to_email);
        } else {
            error_log('✗ mail() failed for: ' . $to_email);
        }

        return $result;
    }

    /**
     * Send generic email via SMTP
     */
    private function sendGenericViaSMTP($to_email, $subject, $html_body) {
        try {
            // Create socket connection
            $socket = @fsockopen($this->smtp_host, $this->smtp_port, $errno, $errstr, 10);

            if (!$socket) {
                error_log('✗ SMTP Connection failed: ' . $errstr . ' (' . $errno . ')');
                return false;
            }

            // Read greeting
            $response = $this->readResponse($socket);
            if (strpos($response, '220') === false) {
                fclose($socket);
                error_log('✗ SMTP Server not responding properly');
                return false;
            }

            // Send EHLO
            $this->sendCommand($socket, 'EHLO localhost');
            $response = $this->readResponse($socket);

            // Start TLS
            $this->sendCommand($socket, 'STARTTLS');
            $response = $this->readResponse($socket);

            if (strpos($response, '220') === false) {
                error_log('✗ TLS negotiation failed');
                fclose($socket);
                return false;
            }

            // Enable crypto
            stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);

            // Send EHLO again after TLS
            $this->sendCommand($socket, 'EHLO localhost');
            $response = $this->readResponse($socket);

            // AUTH LOGIN
            $this->sendCommand($socket, 'AUTH LOGIN');
            $this->readResponse($socket);

            $this->sendCommand($socket, base64_encode($this->smtp_user));
            $this->readResponse($socket);

            $this->sendCommand($socket, base64_encode($this->smtp_password));
            $response = $this->readResponse($socket);

            if (strpos($response, '235') === false) {
                error_log('✗ SMTP Authentication failed');
                fclose($socket);
                return false;
            }

            // Send email
            $this->sendCommand($socket, 'MAIL FROM: <' . $this->from_email . '>');
            $this->readResponse($socket);

            $this->sendCommand($socket, 'RCPT TO: <' . $to_email . '>');
            $this->readResponse($socket);

            $this->sendCommand($socket, 'DATA');
            $this->readResponse($socket);

            // Build email message
            $headers = "From: " . $this->from_name . " <" . $this->from_email . ">\r\n";
            $headers .= "To: " . $to_email . "\r\n";
            $headers .= "Subject: " . $subject . "\r\n";
            $headers .= "MIME-Version: 1.0\r\n";
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
            $headers .= "Content-Transfer-Encoding: 8bit\r\n";
            $headers .= "\r\n";

            $email_message = $headers . $html_body;

            $this->sendCommand($socket, $email_message);
            $this->sendCommand($socket, '.');
            $response = $this->readResponse($socket);

            if (strpos($response, '250') === false) {
                error_log('✗ Email sending failed: ' . $response);
                fclose($socket);
                return false;
            }

            // Quit
            $this->sendCommand($socket, 'QUIT');
            fclose($socket);

            error_log('✓ Email sent via SMTP to: ' . $to_email);
            return true;

        } catch (Exception $e) {
            error_log('✗ SMTP Error: ' . $e->getMessage());
            return false;
        }
    }
    

    
    /**
     * Send SMTP command
     */
    private function sendCommand(&$socket, $command) {
        fwrite($socket, $command . "\r\n");
    }
    
    /**
     * Read SMTP response
     */
    private function readResponse(&$socket) {
        $response = '';
        while ($line = fgets($socket, 512)) {
            $response .= $line;
            if (substr($line, 3, 1) == ' ') break;
        }
        return $response;
    }
    
    /**
     * Build complete email message
     */
    private function buildEmailMessage($to_email, $to_name, $event_name, $registration_code, $event_date, $event_location, $is_private) {
        $subject = 'Event Registration Confirmation - ' . htmlspecialchars($event_name);
        $html = $this->getEmailTemplate($to_name, $event_name, $registration_code, $event_date, $event_location, $is_private);
        
        $headers = "From: " . $this->from_name . " <" . $this->from_email . ">\r\n";
        $headers .= "To: " . $to_name . " <" . $to_email . ">\r\n";
        $headers .= "Subject: " . $subject . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";
        $headers .= "\r\n";
        
        return $headers . $html;
    }
    

}
?>

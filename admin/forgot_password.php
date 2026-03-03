<?php
session_start();

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    include 'db.php';
    include '../client/includes/email_config.php';
    include '../client/includes/SMTPMailer.php';
    
    $email = isset($_POST['email']) ? $conn->real_escape_string(trim($_POST['email'])) : '';
    
    if (!empty($email)) {
        // Check if email exists in admins table
        $check_sql = "SELECT admin_id, email, full_name FROM admins WHERE email = '$email'";
        $result = $conn->query($check_sql);
        
        if ($result && $result->num_rows > 0) {
            $user = $result->fetch_assoc();
            $user_id = $user['admin_id'];
            $user_email = $user['email'];
            $user_name = $user['full_name'];
            
            // Generate secure reset token
            $reset_token = bin2hex(random_bytes(32));
            $token_hash = hash('sha256', $reset_token);
            $expiry_time = date('Y-m-d H:i:s', strtotime('+1 hour'));
            
            error_log("=== PASSWORD RESET REQUEST ===");
            error_log("Admin ID: $user_id");
            error_log("Email: $user_email");
            error_log("Reset Token (first 20 chars): " . substr($reset_token, 0, 20) . "...");
            error_log("Token Hash (first 20 chars): " . substr($token_hash, 0, 20) . "...");
            
            // Create table if doesn't exist
            $check_table = "CREATE TABLE IF NOT EXISTS password_reset_tokens (
                token_id INT AUTO_INCREMENT PRIMARY KEY,
                admin_id INT NOT NULL,
                token_hash VARCHAR(255) NOT NULL UNIQUE,
                expiry_time DATETIME NOT NULL,
                used BOOLEAN DEFAULT FALSE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (admin_id) REFERENCES admins(admin_id) ON DELETE CASCADE,
                INDEX(token_hash),
                INDEX(expiry_time)
            )";
            
            if (!$conn->query($check_table)) {
                error_log("✗ Failed to create password_reset_tokens table: " . $conn->error);
                $message = 'Database error. Please try again later.';
                $message_type = 'error';
            } else {
                error_log("✓ password_reset_tokens table verified/created");
                
                // Clear any previous unused tokens for this user
                $clear_sql = "DELETE FROM password_reset_tokens WHERE admin_id = $user_id AND used = FALSE";
                if (!$conn->query($clear_sql)) {
                    error_log("⚠ Warning clearing old tokens: " . $conn->error);
                }
                
                // Insert new token
                $insert_sql = "INSERT INTO password_reset_tokens (admin_id, token_hash, expiry_time) 
                              VALUES ($user_id, '$token_hash', '$expiry_time')";
                
                error_log("Insert query: " . substr($insert_sql, 0, 80) . "...");
                
                if ($conn->query($insert_sql)) {
                    error_log("✓ Reset token stored successfully");
                    
                    // Generate reset link
                    $reset_url = "http://" . $_SERVER['HTTP_HOST'] . "/FAQ/admin/reset_password.php?token=" . $reset_token;
                    error_log("Reset URL: $reset_url");
                    
                    // Prepare email content
                    $email_subject = EMAIL_SUBJECT_PREFIX . " Password Reset Request";
                    $email_body = "
                    <html>
                    <head>
                        <style>
                            body { font-family: Arial, sans-serif; background-color: #f5f5f5; }
                            .email-container { max-width: 600px; margin: 0 auto; background-color: #ffffff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
                            .header { background-color: #4f46e5; color: white; padding: 20px; border-radius: 8px 8px 0 0; text-align: center; }
                            .header h2 { margin: 0; font-size: 24px; }
                            .content { padding: 20px; color: #333; }
                            .content p { line-height: 1.6; margin: 10px 0; }
                            .reset-button { 
                                display: inline-block; 
                                background-color: #4f46e5; 
                                color: white; 
                                padding: 12px 30px; 
                                border-radius: 4px; 
                                text-decoration: none; 
                                margin: 20px 0;
                                font-weight: bold;
                            }
                            .reset-button:hover { background-color: #4038ca; }
                            .footer { background-color: #f5f5f5; padding: 15px; text-align: center; font-size: 12px; color: #666; border-radius: 0 0 8px 8px; }
                            .warning { background-color: #fff3cd; padding: 10px; border-radius: 4px; margin: 15px 0; color: #856404; }
                        </style>
                    </head>
                    <body>
                        <div class='email-container'>
                            <div class='header'>
                                <h2>Password Reset Request</h2>
                            </div>
                            <div class='content'>
                                <p>Hello <strong>$user_name</strong>,</p>
                                <p>We received a request to reset your password for your Intellismart FAQ Admin account. If you didn't make this request, you can ignore this email.</p>
                                <p><strong>To reset your password, click the button below:</strong></p>
                                <center>
                                    <a href='$reset_url' class='reset-button'>Reset Your Password</a>
                                </center>
                                <p>Or copy and paste this link in your browser:</p>
                                <p style='background-color: #f5f5f5; padding: 10px; border-radius: 4px; word-break: break-all;'>$reset_url</p>
                                <div class='warning'>
                                    <strong>⏰ This link will expire in 1 hour.</strong><br>
                                    For security reasons, you need to reset your password within 1 hour of receiving this email.
                                </div>
                                <p>If you have any questions or didn't request a password reset, please contact your administrator.</p>
                            </div>
                            <div class='footer'>
                                <p>&copy; " . date('Y') . " Intellismart FAQ System. All rights reserved.</p>
                            </div>
                        </div>
                    </body>
                    </html>
                    ";
                    
                    // Send email using SMTPMailer
                    try {
                        $mailer = new SMTPMailer(
                            SMTP_HOST,
                            SMTP_PORT,
                            SMTP_USER,
                            SMTP_PASSWORD,
                            EMAIL_FROM,
                            EMAIL_FROM_NAME
                        );
                        
                        if ($mailer->sendGenericEmail($user_email, $email_subject, $email_body)) {
                            $message = 'Password reset link has been sent to your email address. Please check your email and click the reset link to proceed.';
                            $message_type = 'success';
                            error_log("✓ Reset email sent successfully to: $user_email");
                        } else {
                            $message = 'Failed to send reset email. Please try again later.';
                            $message_type = 'error';
                            error_log("✗ Failed to send reset email to: $user_email");
                        }
                    } catch (Exception $e) {
                        $message = 'Error sending email: ' . $e->getMessage();
                        $message_type = 'error';
                        error_log("✗ Exception while sending reset email: " . $e->getMessage());
                    }
                } else {
                    $message = 'Database error. Please try again later.';
                    $message_type = 'error';
                    error_log("✗ Failed to insert reset token: " . $conn->error);
                }
            }
        } else {
            // Email not found - show generic message for security
            $message = 'The provided email is not existing to this FAQ System';
            $message_type = 'success';
            error_log("⚠ Password reset requested for non-existent email: $email");
        }
        
        $conn->close();
    } else {
        $message = 'Please enter your email address.';
        $message_type = 'error';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HR Genie | Forgot Password</title>
    <link rel="icon" type="image/jpeg" href="assets/img/intellismart.jpg">
    <link rel="stylesheet" href="login-style.css">
    <style>
        .forgot-form-container {
            max-width: 400px;
            margin: 0 auto;
        }
        
        .alert {
            padding: 1rem;
            border-radius: 8px;
            margin-bottom: 1.5rem;
            font-size: 0.875rem;
            font-weight: 500;
        }
        
        .alert-success {
            background-color: #D1FAE5;
            border: 1px solid #6EE7B7;
            color: #065F46;
        }
        
        .alert-error {
            background-color: #FEE2E2;
            border: 1px solid #FECACA;
            color: #991B1B;
        }
        
        .back-link {
            text-align: center;
            margin-top: 1rem;
        }
        
        .back-link a {
            color: #3B82F6;
            text-decoration: none;
        }
        
        .back-link a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="login-container">
        <!-- Logo at top left -->
        <div class="top-logo">
            <h1 style="color: white;">HR Genie</h1>
        </div>

        <!-- Left Panel - Same as login -->
        <div class="left-panel">
            <div class="slideshow-container">
                 <div class="slide active">
                    <img src="assets/img/login3.png" alt="Slide 1" class="slide-image">
                </div>
                <div class="slide active">
                    <img src="assets/img/login2.png" alt="Slide 2" class="slide-image">
                </div>
                <div class="slide">
                    <img src="assets/img/login3.png" alt="Slide 3" class="slide-image">
                </div>
            </div>
            
            <!-- Decorative shapes overlay -->
            <div class="shapes-overlay">
                <div class="shape shape-1"></div>
                <div class="shape shape-2"></div>
                <div class="shape shape-3"></div>
                <div class="shape shape-4"></div>
                <div class="shape shape-5"></div>
            </div>
            
            <!-- Slide indicators -->
            <div class="slide-indicators">
                <span class="indicator active" data-slide="0"></span>
                <span class="indicator" data-slide="1"></span>
                <span class="indicator" data-slide="2"></span>
            </div>
        </div>

        <!-- Right Panel - Forgot Password Form -->
        <div class="right-panel">
            <div class="login-form-container forgot-form-container">
                <div class="form-header">
                    <h2 class="form-logo">Hrdotnet Genie</h2>
                    <h3 class="form-title">Forgot Password</h3>
                    <p class="form-subtitle">Enter your email address and we'll send you a password reset link.</p>
                </div>

                <?php if ($message): ?>
                    <div class="alert alert-<?php echo $message_type; ?>">
                        <?php echo htmlspecialchars($message); ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" class="login-form">
                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input 
                            type="email" 
                            id="email" 
                            name="email" 
                            placeholder="Enter your email address"
                            required
                            autocomplete="email"
                        >
                    </div>

                    <button type="submit" class="login-btn">
                        Reset Password
                    </button>
                </form>
                
                <div class="back-link">
                    <a href="login.php">← Back to Login</a>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Slideshow functionality (same as login.php)
        let currentSlide = 0;
        const slides = document.querySelectorAll('.slide');
        const indicators = document.querySelectorAll('.indicator');
        const totalSlides = slides.length;

        function showSlide(index) {
            slides.forEach(slide => slide.classList.remove('active'));
            indicators.forEach(indicator => indicator.classList.remove('active'));
            
            slides[index].classList.add('active');
            indicators[index].classList.add('active');
        }

        function nextSlide() {
            currentSlide = (currentSlide + 1) % totalSlides;
            showSlide(currentSlide);
        }

        // Auto-advance slideshow every 5 seconds
        setInterval(nextSlide, 5000);

        // Manual indicator click
        indicators.forEach((indicator, index) => {
            indicator.addEventListener('click', () => {
                currentSlide = index;
                showSlide(currentSlide);
            });
        });
    </script>
</body>
</html>
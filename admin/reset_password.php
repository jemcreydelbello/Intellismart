<?php
session_start();
include 'db.php';

$message = '';
$message_type = '';
$token = isset($_GET['token']) ? trim($_GET['token']) : '';
$token_valid = false;
$admin_id = null;

// Debug logging
error_log("=== PASSWORD RESET DEBUG ===");
error_log("Token received: " . (!empty($token) ? substr($token, 0, 10) . "..." : "EMPTY"));

// Validate token if provided via GET
if (!empty($token)) {
    $token_hash = hash('sha256', $token);
    error_log("Token hash: " . substr($token_hash, 0, 10) . "...");
    
    // Check if token exists and is not expired
    $token_hash_escaped = $conn->real_escape_string($token_hash);
    $check_sql = "SELECT admin_id, expiry_time, used FROM password_reset_tokens 
                  WHERE token_hash = '$token_hash_escaped'
                  LIMIT 1";
    
    error_log("Execute query: $check_sql");
    
    $result = $conn->query($check_sql);
    
    if (!$result) {
        error_log("✗ Query error: " . $conn->error);
    } else {
        error_log("✓ Query executed, rows found: " . $result->num_rows);
        
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            error_log("Token found - Admin ID: " . $row['admin_id'] . ", Used: " . $row['used'] . ", Expiry: " . $row['expiry_time']);
            
            // Check if token is expired
            $expiry_time = new DateTime($row['expiry_time']);
            $now = new DateTime();
            
            error_log("Current time: " . $now->format('Y-m-d H:i:s'));
            error_log("Expiry time: " . $expiry_time->format('Y-m-d H:i:s'));
            error_log("Is expired: " . ($now > $expiry_time ? "YES" : "NO"));
            error_log("Is used: " . ($row['used'] ? "YES" : "NO"));
            
            if ($now <= $expiry_time && !$row['used']) {
                $admin_id = $row['admin_id'];
                $token_valid = true;
                error_log("✓ Token is VALID");
            } else {
                $message = 'Invalid or expired reset link. Please request a new password reset.';
                $message_type = 'error';
                error_log("✗ Token is INVALID - Expired or already used");
            }
        } else {
            $message = 'Invalid or expired reset link. Please request a new password reset.';
            $message_type = 'error';
            error_log("✗ Token not found in database");
        }
    }
} else {
    error_log("✗ No token provided in URL");
}

error_log("=== END DEBUG ===\n");

// Handle password reset form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $token_valid) {
    $new_password = isset($_POST['new_password']) ? $_POST['new_password'] : '';
    $confirm_password = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';
    
    // Validate passwords
    if (empty($new_password) || empty($confirm_password)) {
        $message = 'Please enter a password in both fields.';
        $message_type = 'error';
    } elseif (strlen($new_password) < 8) {
        $message = 'Password must be at least 8 characters long.';
        $message_type = 'error';
    } elseif (!preg_match('/[A-Z]/', $new_password)) {
        $message = 'Password must contain at least one uppercase letter.';
        $message_type = 'error';
    } elseif (!preg_match('/[a-z]/', $new_password)) {
        $message = 'Password must contain at least one lowercase letter.';
        $message_type = 'error';
    } elseif (!preg_match('/[0-9]/', $new_password)) {
        $message = 'Password must contain at least one number.';
        $message_type = 'error';
    } elseif ($new_password !== $confirm_password) {
        $message = 'Passwords do not match.';
        $message_type = 'error';
    } else {
        // Hash the new password
        $password_hash = password_hash($new_password, PASSWORD_BCRYPT);
        $password_hash = $conn->real_escape_string($password_hash);
        $token_hash = hash('sha256', $token);
        $token_hash_escaped = $conn->real_escape_string($token_hash);
        
        // Update password and mark token as used
        $conn->begin_transaction();
        
        try {
            // Update admin password
            $update_sql = "UPDATE admins SET password_hash = '$password_hash' WHERE admin_id = $admin_id";
            error_log("Updating password for admin_id: $admin_id");
            
            if (!$conn->query($update_sql)) {
                throw new Exception("Failed to update password: " . $conn->error);
            }
            
            // Mark token as used
            $mark_used_sql = "UPDATE password_reset_tokens SET used = TRUE WHERE token_hash = '$token_hash_escaped'";
            if (!$conn->query($mark_used_sql)) {
                throw new Exception("Failed to mark token as used: " . $conn->error);
            }
            
            $conn->commit();
            
            $message = 'Your password has been reset successfully! You can now log in with your new password.';
            $message_type = 'success';
            $token_valid = false; // Disable form after successful reset
            
            error_log("✓ Password reset successful for admin_id: $admin_id");
            
        } catch (Exception $e) {
            $conn->rollback();
            $message = 'Error resetting password: ' . $e->getMessage();
            $message_type = 'error';
            error_log("✗ Password reset failed: " . $e->getMessage());
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password | Hrdotnet Genie</title>
    <link rel="icon" type="image/jpeg" href="assets/img/intellismart.jpg">
    <link rel="stylesheet" href="login-style.css">
    <style>
        .reset-form-container {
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
            font-size: 0.875rem;
        }
        
        .back-link a:hover {
            text-decoration: underline;
        }

        .password-requirements {
            background-color: #f9fafb;
            padding: 1rem;
            border-radius: 4px;
            margin-top: 1rem;
            margin-bottom: 1.5rem;
            font-size: 0.875rem;
            color: #515151;
            border-left: 4px solid #8c8c8c;
        }

        .password-requirements ul {
            margin: 8px 0;
            padding-left: 20px;
        }

        .password-requirements li {
            margin: 4px 0;
            transition: color 0.3s;
        }

        .password-requirements li.met {
            color: #0004fd;
        }

        .password-requirements li.unmet {
            color: #8c8c8c;
        }

        .form-group {
            margin-bottom: 1rem;
        }

        .form-group label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 500;
            color: #333;
            font-size: 0.875rem;
        }

        .form-group input {
            width: 100%;
            padding: 0.75rem;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 1rem;
            box-sizing: border-box;
        }

        .form-group input:focus {
            outline: none;
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }

        .submit-btn {
            width: 100%;
            padding: 0.75rem;
            background-color: #4f46e5;
            color: white;
            border: none;
            border-radius: 4px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: background-color 0.3s;
        }

        .submit-btn:hover {
            background-color: #4038ca;
        }

        .submit-btn:disabled {
            background-color: #ccc;
            cursor: not-allowed;
        }
    </style>
</head>
<body>
    <div class="login-container">
        <!-- Logo at top left -->
        <div class="top-logo">
            <h1 style="color: white;">HR Genie</h1>
        </div>

        <!-- Left Panel -->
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

        <!-- Right Panel - Reset Password Form -->
        <div class="right-panel">
            <div class="login-form-container reset-form-container">
                <div class="form-header">
                    <h2 class="form-logo">HR Genie</h2>
                    <h3 class="form-title">Reset Your Password</h3>
                    <p class="form-subtitle">Enter your new password below</p>
                </div>

                <?php if ($message): ?>
                    <div class="alert alert-<?php echo $message_type; ?>">
                        <?php echo htmlspecialchars($message); ?>
                    </div>
                <?php endif; ?>

                <?php if ($token_valid): ?>
                    <form method="POST" action="" class="login-form" id="resetPasswordForm">
                        <div class="form-group">
                            <label for="new_password">New Password</label>
                            <input 
                                type="password" 
                                id="new_password" 
                                name="new_password" 
                                placeholder="Enter your new password"
                                required
                                minlength="8"
                            >
                        </div>

                        <div class="form-group">
                            <label for="confirm_password">Confirm Password</label>
                            <input 
                                type="password" 
                                id="confirm_password" 
                                name="confirm_password" 
                                placeholder="Re-enter your new password"
                                required
                                minlength="8"
                            >
                        </div>

                        <div class="password-requirements">
                            <strong>Password Requirements:</strong>
                            <ul>
                                <li id="req-length" class="unmet"> At least 8 characters</li>
                                <li id="req-uppercase" class="unmet"> At least one uppercase letter</li>
                                <li id="req-lowercase" class="unmet"> At least one lowercase letter</li>
                                <li id="req-number" class="unmet"> At least one number required</li>
                                <li id="req-match" class="unmet"> New Password and Confirm Password match</li>
                            </ul>
                        </div>

                        <button type="submit" class="login-btn" id="submitBtn" disabled>
                            Reset Password
                        </button>
                    </form>
                <?php elseif ($message_type === 'success'): ?>
                    <div style="text-align: center; margin-top: 2rem;">
                        <p style="color: #065F46; font-size: 1rem; margin-bottom: 1.5rem;">
                            ✓ Your password has been reset successfully!
                        </p>
                        <a href="login.php" class="login-btn" style="display: inline-block; text-decoration: none;">
                            Go to Login
                        </a>
                    </div>
                <?php else: ?>
                    <div style="text-align: center; margin-top: 2rem;">
                        <p style="color: #991B1B; font-size: 1rem; margin-bottom: 1.5rem;">
                            This password reset link is invalid or has expired.
                        </p>
                        <a href="forgot_password.php" class="login-btn" style="display: inline-block; text-decoration: none;">
                            Request New Reset Link
                        </a>
                    </div>
                <?php endif; ?>
                
                <?php if (!($message_type === 'success')): ?>
                    <div class="back-link">
                        <a href="login.php">← Back to Login</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        // Slideshow functionality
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

        // Password validation with requirements
        const passwordInput = document.getElementById('new_password');
        const confirmInput = document.getElementById('confirm_password');
        const submitBtn = document.getElementById('submitBtn');
        
        if (passwordInput) {
            passwordInput.addEventListener('input', function() {
                validatePassword(this.value);
            });
        }

        if (confirmInput) {
            confirmInput.addEventListener('input', function() {
                validatePassword(document.getElementById('new_password').value);
            });
        }

        function validatePassword(password) {
            // Check each requirement
            const hasLength = password.length >= 8;
            const hasUppercase = /[A-Z]/.test(password);
            const hasLowercase = /[a-z]/.test(password);
            const hasNumber = /[0-9]/.test(password);
            
            // Update requirement display
            updateRequirement('req-length', hasLength);
            updateRequirement('req-uppercase', hasUppercase);
            updateRequirement('req-lowercase', hasLowercase);
            updateRequirement('req-number', hasNumber);
            
            // Check if passwords match
            const passwordsMatch = confirmInput && password === confirmInput.value && password.length > 0;
            updateRequirement('req-match', passwordsMatch);
            
            // Enable submit button only if all requirements are met and passwords match
            const allRequirementsMet = hasLength && hasUppercase && hasLowercase && hasNumber;
            const isComplete = allRequirementsMet && (passwordsMatch || !confirmInput.value);
            
            if (submitBtn) {
                submitBtn.disabled = !isComplete;
            }
        }

        function updateRequirement(elementId, isMet) {
            const element = document.getElementById(elementId);
            if (element) {
                if (isMet) {
                    element.classList.remove('unmet');
                    element.classList.add('met');
                } else {
                    element.classList.remove('met');
                    element.classList.add('unmet');
                }
            }
        }
    </script>
</body>
</html>

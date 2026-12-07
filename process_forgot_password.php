<?php
require 'db.php';
require 'vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

date_default_timezone_set('Asia/Bangkok');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['email'])) {
    $email = trim($_POST['email']);

    $query = "SELECT * FROM users WHERE email = ?";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $token = bin2hex(random_bytes(50));
        $expiry = date('Y-m-d H:i:s', strtotime('+1 hour'));

        $updateQuery = "UPDATE users SET reset_token = ?, reset_expiry = ? WHERE email = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("sss", $token, $expiry, $email);
        if (!$stmt->execute()) {
            echo "Error updating token: " . $stmt->error;
            exit;
        }

        $resetLink = "https://web-stock.site.je/reset_password.php?token=$token";
        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = "UTF-8";
            $mail->isSMTP();
            $mail->Host = 'smtp.gmail.com';
            $mail->SMTPAuth = true;
            $mail->Username = 'respond.noreply@gmail.com';
            $mail->Password = 'lucagvjbtwnbxzit';
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = 587;
        
            $mail->setFrom('noreply@mail.com', 'noreply');
        
            $mail->addAddress($email);
        
            $mail->isHTML(true);
            $mail->Subject = 'เปลี่ยนรหัสผ่าน';
            $mail->Body = "กดเพื่อเปลี่ยนรหัสผ่าน <a href='$resetLink'>$resetLink</a>";
        
            $mail->send();
            echo "<script>alert('ลิงค์รีเซ็ตส่งไปที่อีเมล์ของคุณแล้ว'); window.location.href = 'login.php';</script>";
        } catch (Exception $e) {
            echo "Failed to send email. Error: {$mail->ErrorInfo}";
        }        
        
    } else {
        echo "<script>alert('อีเมลนี้ไม่ได้ลงทะเบียน!'); window.history.back();</script>";
    }
}
?>
<?php
session_start();

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

$dbHost = 'localhost';
$dbUser = 'root';
$dbPass = '';
$dbName = 'pilldispenser';

$errorMsg = '';
$successMsg = '';

mysqli_report(MYSQLI_REPORT_OFF);
$conn = mysqli_connect($dbHost, $dbUser, $dbPass, $dbName);

if (!$conn) {
    $errorMsg = 'Database connection failed: ' . mysqli_connect_error();
} else {
    $roleColumn = $conn->query("SHOW COLUMNS FROM tbluser LIKE 'role'");
    if (!$roleColumn) {
        $errorMsg = 'Could not check the user role schema.';
    } elseif ($roleColumn->num_rows === 0 && !$conn->query(
        "ALTER TABLE tbluser ADD COLUMN role ENUM('user', 'admin') NOT NULL DEFAULT 'user'"
    )) {
        $errorMsg = 'Could not add user roles to the database.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['signin'])) {
        $user = trim($_POST['signinEmail'] ?? '');
        $password = trim($_POST['signinPassword'] ?? '');

        if ($user === '' || $password === '') {
            $errorMsg = 'Please fill in all login fields.';
        } elseif ($conn && $errorMsg === '') {
            $stmt = $conn->prepare('SELECT id, user, password, role FROM tbluser WHERE user = ? LIMIT 1');
            $stmt->bind_param('s', $user);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result && $result->num_rows > 0) {
                $row = $result->fetch_assoc();

                $storedPassword = $row['password'];
                $passwordMatch = ($password === $storedPassword) || password_verify($password, $storedPassword);

                if ($passwordMatch) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $row['id'];
                    $_SESSION['user'] = $row['user'];
                    $_SESSION['role'] = $row['role'] === 'admin' ? 'admin' : 'user';
                    $_SESSION['isLoggedIn'] = true;
                    $destination = $_SESSION['role'] === 'admin' ? 'admin.php' : 'pilldispenser.php';
                    echo "<script>
                        localStorage.setItem('isLoggedIn', 'true');
                        window.location.href = " . json_encode($destination) . ";
                    </script>";
                    exit;
                }
            }

            $errorMsg = 'Invalid username or password.';
        }
    }

    if (isset($_POST['signup'])) {
        $name = trim($_POST['signupName'] ?? '');
        $user = trim($_POST['signupEmail'] ?? '');
        $password = trim($_POST['signupPassword'] ?? '');

        if ($name === '' || $user === '' || $password === '') {
            $errorMsg = 'Please fill in all sign-up fields.';
        } elseif ($conn && $errorMsg === '') {
            $check = $conn->prepare('SELECT id FROM tbluser WHERE user = ? LIMIT 1');
            $check->bind_param('s', $user);
            $check->execute();
            $checkResult = $check->get_result();

            if ($checkResult && $checkResult->num_rows > 0) {
                $errorMsg = 'This user already exists.';
            } else {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $role = 'user';
                $insert = $conn->prepare('INSERT INTO tbluser (user, password, role) VALUES (?, ?, ?)');
                $insert->bind_param('sss', $user, $hashedPassword, $role);

                if ($insert->execute()) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $conn->insert_id;
                    $_SESSION['user'] = $user;
                    $_SESSION['role'] = 'user';
                    $_SESSION['isLoggedIn'] = true;
                    echo "<script>
                        localStorage.setItem('isLoggedIn', 'true');
                        window.location.href = 'pilldispenser.php';
                    </script>";
                    exit;
                } else {
                    $errorMsg = 'Sign up failed. Please try again.';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AUTO PILL DISPENSER - Login</title>
    <link rel="stylesheet" href="login.css">
</head>
<body class="auth-body">
    <div class="auth-container">
        <h1>AUTO PILL DISPENSER</h1>
        <p>Distributed Client–Server Embedded System</p>

        <?php if (!empty($errorMsg)): ?>
            <div id="errorMsg" class="error-msg" style="display:block;"><?php echo htmlspecialchars($errorMsg); ?></div>
        <?php else: ?>
            <div id="errorMsg" class="error-msg"></div>
        <?php endif; ?>

        <div id="signInForm">
            <h2 class="auth-form-title">Sign In</h2>
            <form method="POST" action="<?php echo htmlspecialchars($_SERVER['PHP_SELF']); ?>">
                <div class="form-group">
                    <label for="signinEmail">Email or Username</label>
                    <input type="text" id="signinEmail" name="signinEmail" placeholder="Enter your email" required>
                </div>
                <div class="form-group">
                    <label for="signinPassword">Password</label>
                    <input type="password" id="signinPassword" name="signinPassword" placeholder="Enter your password" required>
                </div>
                <button type="submit" class="btn-auth" name="signin">Sign In</button>
            </form>
            <div class="switch-text">
                Don't have an account? <a id="showSignUp">Sign Up</a>
            </div>
        </div>

        <div id="signUpForm" class="hidden">
            <h2 class="auth-form-title">Create Account</h2>
            <form method="POST" action="<?php echo htmlspecialchars($_SERVER['PHP_SELF']); ?>">
                <div class="form-group">
                    <label for="signupName">Full Name</label>
                    <input type="text" id="signupName" name="signupName" placeholder="Enter your full name" required>
                </div>
                <div class="form-group">
                    <label for="signupEmail">Email</label>
                    <input type="email" id="signupEmail" name="signupEmail" placeholder="Enter your email" required>
                </div>
                <div class="form-group">
                    <label for="signupPassword">Password</label>
                    <input type="password" id="signupPassword" name="signupPassword" placeholder="Create a password" required>
                </div>
                <button type="submit" class="btn-auth" name="signup">Sign Up</button>
            </form>
            <div class="switch-text">
                Already have an account? <a id="showSignIn">Sign In</a>
            </div>
        </div>
    </div>

    <script>
        const signInForm = document.getElementById('signInForm');
        const signUpForm = document.getElementById('signUpForm');
        const showSignUp = document.getElementById('showSignUp');
        const showSignIn = document.getElementById('showSignIn');
        const errorMsg = document.getElementById('errorMsg');

        showSignUp.addEventListener('click', () => {
            signInForm.classList.add('hidden');
            signUpForm.classList.remove('hidden');
            if (errorMsg) errorMsg.style.display = 'none';
        });

        showSignIn.addEventListener('click', () => {
            signUpForm.classList.add('hidden');
            signInForm.classList.remove('hidden');
            if (errorMsg) errorMsg.style.display = 'none';
        });
    </script>
</body>
</html>

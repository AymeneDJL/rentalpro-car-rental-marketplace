<?php
// --- 1. CONFIGURATION ---
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'djelata_aymene'); // Updated DB Name

session_start();

// --- 2. SYSTEM LOGIC ---
class CarRentalSystem {
    public $pdo;
    public $error = null;
    public $success = null;

    public function __construct() {
        $this->connectDB();
        // FLASH MESSAGE SYSTEM
        if (isset($_SESSION['flash_error'])) {
            $this->error = $_SESSION['flash_error'];
            unset($_SESSION['flash_error']);
        }
        if (isset($_SESSION['flash_success'])) {
            $this->success = $_SESSION['flash_success'];
            unset($_SESSION['flash_success']);
        }
        // --- AUTO-SEEDER: Create a Mock Review if none exist ---
        // 1. Get the first car
        $firstCar = $this->pdo->query("SELECT car_id FROM cars LIMIT 1")->fetch();
        if ($firstCar) {
            // 2. Create a Mock Client (if not exists)
            $this->pdo->exec("INSERT IGNORE INTO clients (first_name, last_name, email, phone, driver_license, password_hash) VALUES ('Alice', 'Wonder', 'reviewer@test.com', '0559999999', 'DL-REVIEWER', '" . password_hash('123', PASSWORD_DEFAULT) . "')");
            $clientId = $this->pdo->query("SELECT client_id FROM clients WHERE email='reviewer@test.com'")->fetchColumn();
            
            // 3. Create a Completed Rental (if not exists)
            $checkRental = $this->pdo->prepare("SELECT rental_id FROM rentals WHERE client_id = ? AND car_id = ? AND status = 'completed'");
            $checkRental->execute([$clientId, $firstCar['car_id']]);
            $rentalId = $checkRental->fetchColumn();
            
            if (!$rentalId) {
                $this->pdo->prepare("INSERT INTO rentals (client_id, car_id, status, start_date, end_date, total_price) VALUES (?, ?, 'completed', NOW(), NOW(), 100.00)")->execute([$clientId, $firstCar['car_id']]);
                $rentalId = $this->pdo->lastInsertId();
            }
            
            // 4. Create the Review (if not exists)
            $checkReview = $this->pdo->prepare("SELECT review_id FROM reviews WHERE rental_id = ?");
            $checkReview->execute([$rentalId]);
            if (!$checkReview->fetch()) {
                $this->pdo->prepare("INSERT INTO reviews (rental_id, rating, comment) VALUES (?, 5, 'Absolute perfection! The car was clean and runs smooth. Highly recommend!')")->execute([$rentalId]);
            }
        }
        $this->handlePostRequests();
    }

    private function connectDB() {
        try {
            $this->pdo = new PDO("mysql:host=" . DB_HOST . ";charset=utf8mb4", DB_USER, DB_PASS);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            
            // Create DB if not exists (preserve original logic)
            $this->pdo->exec("CREATE DATABASE IF NOT EXISTS " . DB_NAME . " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $this->pdo->exec("USE " . DB_NAME);
            
            // Check if tables exist, if not, init
            $check = $this->pdo->query("SHOW TABLES LIKE 'clients'");
            if ($check->rowCount() == 0) {
                $this->initTables();
            } else {
                // Ensure new columns/tables for multi-agency exist (safe migrations)
                $this->ensureAgencySchema();
            }
            
            // PATCH: Add address column if missing
            try {
                $this->pdo->exec("ALTER TABLE agencies ADD COLUMN address VARCHAR(255) DEFAULT 'Headquarters'");
            } catch (Exception $e) { /* Ignore if column exists */ }
            // NUCLEAR: Delete the email column from agencies table
            try { $this->pdo->exec("ALTER TABLE agencies DROP COLUMN email"); } catch (Exception $e) { }
        } catch (PDOException $e) { die("CRITICAL DB ERROR: " . $e->getMessage()); }
    }

    private function ensureAgencySchema() {
        // Create agencies table if missing
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS agencies (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            phone VARCHAR(50) UNIQUE,
            logo VARCHAR(255) DEFAULT NULL,
            status ENUM('pending','active','rejected') DEFAULT 'pending',
            contract_cost DECIMAL(10,2) DEFAULT 1000,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");

        // Add agency_id to clients
        try {
            $this->pdo->exec("ALTER TABLE clients ADD COLUMN IF NOT EXISTS agency_id INT DEFAULT NULL");
        } catch (Exception $e) { }

        // Add agency_id to cars
        try {
            $this->pdo->exec("ALTER TABLE cars ADD COLUMN IF NOT EXISTS agency_id INT DEFAULT NULL");
        } catch (Exception $e) { }

        // Add agency_id to staff
        try {
            $this->pdo->exec("ALTER TABLE staff ADD COLUMN IF NOT EXISTS agency_id INT DEFAULT NULL");
            $this->pdo->exec("ALTER TABLE agencies ADD COLUMN IF NOT EXISTS address VARCHAR(255) DEFAULT 'Oran'");
            $this->pdo->exec("ALTER TABLE agencies MODIFY COLUMN address VARCHAR(255) DEFAULT 'Oran'");
            // PATCH: Add 'reserved' status to cars
            try { $this->pdo->exec("ALTER TABLE cars MODIFY COLUMN status ENUM('available', 'rented', 'maintenance', 'reserved') DEFAULT 'available'"); } catch (Exception $e) {}
        } catch (Exception $e) { }
    }

    private function redirect($url, $type, $message) {
        $_SESSION['flash_' . $type] = $message;
        header("Location: $url");
        exit;
    }

    // --- INITIALIZE THE UPDATED SCHEMA (Multi-Agency) ---
    private function initTables() {
        $sqlCommands = [
            // 0. Agencies
            "CREATE TABLE IF NOT EXISTS agencies (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                phone VARCHAR(50) UNIQUE,
                address VARCHAR(255) DEFAULT 'Oran',
                logo VARCHAR(255) DEFAULT NULL,
                status ENUM('pending','active','rejected') DEFAULT 'pending',
                contract_cost DECIMAL(10,2) DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            // 1. Clients (now may belong to agencies; NULL means global client)
            "CREATE TABLE IF NOT EXISTS clients (
                client_id INT AUTO_INCREMENT PRIMARY KEY,
                agency_id INT DEFAULT NULL,
                first_name VARCHAR(50) NOT NULL,
                last_name VARCHAR(50) NOT NULL,
                email VARCHAR(100) UNIQUE NOT NULL,
                phone VARCHAR(20),
                driver_license VARCHAR(50) UNIQUE NOT NULL,
                address VARCHAR(255),
                registration_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                password_hash VARCHAR(255) NOT NULL,
                FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE SET NULL
            )",
            // 2. Cars (each car may belong to an agency)
            "CREATE TABLE IF NOT EXISTS cars (
                car_id INT AUTO_INCREMENT PRIMARY KEY,
                agency_id INT DEFAULT NULL,
                brand VARCHAR(50) NOT NULL,
                model VARCHAR(50) NOT NULL,
                year INT CHECK (year >= 1990),
                license_plate VARCHAR(20) UNIQUE NOT NULL,
                color VARCHAR(30),
                mileage INT DEFAULT 0,
                status ENUM('available', 'rented', 'maintenance') DEFAULT 'available',
                daily_price DECIMAL(10,2) NOT NULL,
                FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE SET NULL
            )",
            // 3. Staff (now belongs to agencies when applicable)
            "CREATE TABLE IF NOT EXISTS staff (
                staff_id INT AUTO_INCREMENT PRIMARY KEY,
                agency_id INT DEFAULT NULL,
                first_name VARCHAR(50) NOT NULL,
                last_name VARCHAR(50) NOT NULL,
                email VARCHAR(100) UNIQUE NOT NULL,
                phone VARCHAR(20),
                role ENUM('admin','agency_admin','agent','mechanic') DEFAULT 'agent',
                password_hash VARCHAR(255) NOT NULL,
                hire_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE SET NULL
            )",
            // 4. Rentals
            "CREATE TABLE IF NOT EXISTS rentals (
                rental_id INT AUTO_INCREMENT PRIMARY KEY,
                client_id INT NOT NULL,
                car_id INT NOT NULL,
                staff_id INT,
                start_date DATE NOT NULL,
                end_date DATE NOT NULL,
                total_price DECIMAL(10,2) NOT NULL,
                status ENUM('pending', 'ongoing', 'completed', 'cancelled', 'rejected') DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (client_id) REFERENCES clients(client_id) ON DELETE CASCADE,
                FOREIGN KEY (car_id) REFERENCES cars(car_id) ON DELETE CASCADE,
                FOREIGN KEY (staff_id) REFERENCES staff(staff_id) ON DELETE SET NULL
            )",
            // 5. Payments
            "CREATE TABLE IF NOT EXISTS payments (
                payment_id INT AUTO_INCREMENT PRIMARY KEY,
                rental_id INT NOT NULL,
                amount DECIMAL(10,2) NOT NULL,
                method ENUM('cash', 'credit_card', 'debit_card', 'bank_transfer') NOT NULL,
                payment_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                status ENUM('paid', 'pending', 'refunded') DEFAULT 'paid',
                FOREIGN KEY (rental_id) REFERENCES rentals(rental_id) ON DELETE CASCADE
            )",
            // 6. Maintenance
            "CREATE TABLE IF NOT EXISTS maintenance (
                maintenance_id INT AUTO_INCREMENT PRIMARY KEY,
                car_id INT NOT NULL,
                description TEXT NOT NULL,
                cost DECIMAL(10,2) DEFAULT 0.00,
                maintenance_date DATE NOT NULL,
                performed_by VARCHAR(100),
                status ENUM('pending', 'in_progress', 'completed') DEFAULT 'in_progress',
                staff_id INT DEFAULT NULL,
                FOREIGN KEY (car_id) REFERENCES cars(car_id) ON DELETE CASCADE
            )",
            // 7. Reviews
            "CREATE TABLE IF NOT EXISTS reviews (
                review_id INT AUTO_INCREMENT PRIMARY KEY,
                rental_id INT NOT NULL,
                rating INT NOT NULL CHECK (rating >= 0 AND rating <= 5),
                comment TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (rental_id) REFERENCES rentals(rental_id) ON DELETE CASCADE
            )"
        ];

        foreach ($sqlCommands as $sql) { $this->pdo->exec($sql); }

        // Triggers (best-effort)
        try {
            $this->pdo->exec("DROP TRIGGER IF EXISTS after_rental_insert");
            $this->pdo->exec("CREATE TRIGGER after_rental_insert AFTER INSERT ON rentals FOR EACH ROW UPDATE cars SET status = 'rented' WHERE car_id = NEW.car_id AND NEW.status = 'ongoing'");
            
            $this->pdo->exec("DROP TRIGGER IF EXISTS after_rental_complete");
            $this->pdo->exec("CREATE TRIGGER after_rental_complete AFTER UPDATE ON rentals FOR EACH ROW BEGIN IF NEW.status = 'completed' THEN UPDATE cars SET status = 'available' WHERE car_id = NEW.car_id; END IF; END");
        } catch (Exception $e) { /* Ignore trigger errors on re-run */ }

        // Auto-patch: Add 'status' column to maintenance if it's missing
        try {
            $this->pdo->exec("ALTER TABLE maintenance ADD COLUMN status ENUM('pending', 'in_progress', 'completed') DEFAULT 'in_progress'");
        } catch (Exception $e) {
            // Ignore error if column already exists
        }

        // Auto-patch: Add 'staff_id' column if missing
        try {
            $this->pdo->exec("ALTER TABLE maintenance ADD COLUMN staff_id INT DEFAULT NULL");
        } catch (Exception $e) {
            // Ignore if column already exists
        }

        // Auto-patch: Create Reviews Table
        try {
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS reviews (
                review_id INT AUTO_INCREMENT PRIMARY KEY,
                rental_id INT NOT NULL,
                rating INT NOT NULL CHECK (rating >= 0 AND rating <= 5),
                comment TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (rental_id) REFERENCES rentals(rental_id) ON DELETE CASCADE
            )");
        } catch (Exception $e) {}

        $this->seedData();
    }

    private function seedData() {
        // If staff already exists, skip seeding
        if ($this->pdo->query("SELECT COUNT(*) FROM staff")->fetchColumn() > 0) return;
        $pass = password_hash('pass123', PASSWORD_DEFAULT);

        // Create a default agency and staff tied to it (Main Agency) so seeded staff/cars are tied
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("INSERT INTO agencies (name, phone, status, contract_cost) VALUES (?,?,?,?)");
            $stmt->execute(['Main Agency', '0550000000', 'active', 0.00]);
            $agencyId = $this->pdo->lastInsertId();

            // Seed Staff (global admin + agency staff)
            $stmt = $this->pdo->prepare("INSERT INTO staff (agency_id, first_name, last_name, email, phone, role, password_hash) VALUES (?,?,?,?,?,?,?)");
            // Global admin (no agency_id)
            $this->pdo->prepare("INSERT INTO staff (agency_id, first_name, last_name, email, phone, role, password_hash) VALUES (?,?,?,?,?,?,?)")
                 ->execute([NULL, 'Admin', 'Boss', 'admin@agency.com', '0550000000', 'admin', $pass]);
            // Agency admin for Main Agency
            $stmt->execute([$agencyId, 'Agency', 'Owner', 'owner@mainagency.com', '0551111111', 'agency_admin', $pass]);
            // Agent and mechanic under main agency
            $stmt->execute([$agencyId, 'Agent', 'Smith', 'agent@agency.com', '0552222222', 'agent', $pass]);
            $stmt->execute([$agencyId, 'Mike', 'Mechanic', 'mech@agency.com', '0553333333', 'mechanic', $pass]);

            // Seed Client as global client (no agency)
            $this->pdo->prepare("INSERT INTO clients (agency_id, first_name, last_name, email, phone, driver_license, password_hash, address) VALUES (?,?,?,?,?,?,?,?)")
                 ->execute([NULL, 'Alice', 'Client', 'alice@test.com', '0663333333', 'DL-ALICE', $pass, '123 Main St']);

            // Seed cars assigned to the main agency
            $cars = [
                ['Tesla', 'Model 3', 2024, '001-TEST', 'White', 5000, 'available', 120],
                ['Tesla', 'Model S', 2023, '002-TES', 'Black', 8000, 'available', 150],
                ['Toyota', 'Yaris', 2020, '003-YAR', 'Red', 45000, 'available', 40],
                ['Ford', 'Fiesta', 2019, '004-FOR', 'Blue', 60000, 'available', 35],
            ];
            $stmtC = $this->pdo->prepare("INSERT INTO cars (agency_id, brand, model, year, license_plate, color, mileage, status, daily_price) VALUES (?,?,?,?,?,?,?,?,?)");
            foreach ($cars as $c) {
                $stmtC->execute([$agencyId, $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7]]);
            }
            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            // if seeding fails, ignore but log into error for debug
            $this->error = "Seeding failed: " . $e->getMessage();
        }
    }

    // --- 3. CONTROLLER ---
    private function handlePostRequests() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
        $action = $_POST['action'] ?? '';
        $redirectParams = $_GET; 
        unset($redirectParams['action'], $redirectParams['modal']);
        $currentUrl = "?" . http_build_query($redirectParams);

        // --- AGENCY REGISTRATION (public) ---
        if ($action === 'register_agency') {
            $name = trim($_POST['name'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $admin_fname = trim($_POST['admin_fname'] ?? '');
            $admin_lname = trim($_POST['admin_lname'] ?? '');
            $admin_email = trim($_POST['admin_email'] ?? '');
            $admin_phone = trim($_POST['admin_phone'] ?? '');
            $admin_password = $_POST['admin_password'] ?? '';

            if (!$name || !$address || !$phone || !$admin_fname || !$admin_lname || !$admin_email || !$admin_password) {
                $this->redirect($currentUrl, 'error', "All fields can be required for agency registration.");
            }

            // check uniqueness across agencies, staff, clients
            // Agency Email is removed, so we only check Admin Email
            if ($this->emailExists($admin_email)) {
                $this->redirect($currentUrl, 'error', "Admin Email already in use.");
            }
            // Check Agency Phone and Admin Phone
            if ($this->phoneExists($phone)) {
                 $this->redirect($currentUrl, 'error', "Agency Phone already in use.");
            }
            if ($this->phoneExists($admin_phone)) {
                 $this->redirect($currentUrl, 'error', "Admin Phone already in use.");
            }

            // Transactionally create agency + agency_admin staff (contract_cost set to 0 for public, will be filled by admin on approval)
            try {
                $this->pdo->beginTransaction();
                $stmt = $this->pdo->prepare("INSERT INTO agencies (name, phone, address, status, contract_cost) VALUES (?,?,?,?,?)");
                $stmt->execute([$name, $phone, $address, 'pending', 0.00]);
                $agencyId = $this->pdo->lastInsertId();

                $hash = password_hash($admin_password, PASSWORD_DEFAULT);
                $stmtStaff = $this->pdo->prepare("INSERT INTO staff (agency_id, first_name, last_name, email, phone, role, password_hash) VALUES (?,?,?,?,?,?,?)");
                $stmtStaff->execute([$agencyId, $admin_fname, $admin_lname, $admin_email, $admin_phone, 'agency_admin', $hash]);

                $this->pdo->commit();
                $this->redirect($currentUrl, 'success', "Agency registered. Awaiting admin approval.");
            } catch (Exception $e) {
                $this->pdo->rollBack();
                $this->redirect($currentUrl, 'error', "Failed to register agency: " . $e->getMessage());
            }
        }

        // --- ADD AGENCY (Super Admin from modal) ---
        elseif ($action === 'add_agency' && $this->isAdmin()) {
            $name = trim($_POST['name'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $contract_cost = floatval($_POST['contract_cost'] ?? 0);
            
            // Admin Info
            $admin_fname = trim($_POST['admin_fname'] ?? '');
            $admin_lname = trim($_POST['admin_lname'] ?? '');
            $admin_email = trim($_POST['admin_email'] ?? '');
            $admin_phone = trim($_POST['admin_phone'] ?? '');
            $admin_password = $_POST['admin_password'] ?? '';

            if (!$name || !$phone || !$address || !$admin_fname || !$admin_lname || !$admin_email || !$admin_password) {
                $this->redirect($currentUrl, 'error', "All fields (including Address) are required.");
            }

            // Uniqueness Check (Agencies(Phone only since email is removed), Staff, Client)
            // Note: We are no longer checking Agency Email uniqueness because we don't collect it.
            
            // CHECK 1: Is PHONE used by another Agency?
            $checkAgency = $this->pdo->prepare("SELECT id FROM agencies WHERE phone = ?");
            $checkAgency->execute([$phone]);
            if ($checkAgency->fetch()) {
                $this->redirect($currentUrl, 'error', "Error: This Agency Phone is already registered.");
            }
            
            // CHECK 2: Is Admin Email/Phone used by ANY Staff or Client?
            if ($this->emailExists($admin_email)) {
                $this->redirect($currentUrl, 'error', "Error: Admin Email is already in use.");
            }
            if ($this->phoneExists($admin_phone)) {
                $this->redirect($currentUrl, 'error', "Error: Admin Phone is already in use.");
            }

            try {
                $this->pdo->beginTransaction();
                // We insert NULL for email since it's not provided
                $stmt = $this->pdo->prepare("INSERT INTO agencies (name, phone, address, status, contract_cost) VALUES (?,?,?,?,?)");
                $stmt->execute([$name, $phone, $address, 'active', $contract_cost]); 
                $agencyId = $this->pdo->lastInsertId();

                $hash = password_hash($admin_password, PASSWORD_DEFAULT);
                $stmtStaff = $this->pdo->prepare("INSERT INTO staff (agency_id, first_name, last_name, email, phone, role, password_hash) VALUES (?,?,?,?,?,?,?)");
                $stmtStaff->execute([$agencyId, $admin_fname, $admin_lname, $admin_email, $admin_phone, 'agency_admin', $hash]);

                $this->pdo->commit();
                $this->redirect($currentUrl, 'success', "Agency created successfully!");
            } catch (Exception $e) {
                $this->pdo->rollBack();
                $this->redirect($currentUrl, 'error', "Failed to create agency: " . $e->getMessage());
            }
        }

        // --- AUTHENTICATION (Split Table Logic) ---
        if ($action === 'login') {
            $email = $_POST['email'];
            $pass = $_POST['password'];

            // 1. Check Staff (now includes agency staff and global admins)
            $stmt = $this->pdo->prepare("SELECT * FROM staff WHERE email = ?");
            $stmt->execute([$email]);
            $staff = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($staff && password_verify($pass, $staff['password_hash'])) {
                // If staff belongs to an agency that's pending/rejected and is not global admin, disallow login
                if (!empty($staff['agency_id'])) {
                    $ag = $this->getAgencyById($staff['agency_id']);
                    if ($ag && $ag['status'] !== 'active' && $staff['role'] !== 'admin') {
                        $this->redirect($currentUrl, 'error', "Your agency is not active yet. Please wait for approval.");
                    }
                }
                $_SESSION['user'] = $staff;
                $_SESSION['user_type'] = 'staff';
                // Normalize role string for UI logic compatibility (existing logic uses 'admin','agent','mechanic')
                if ($staff['role'] === 'admin') {
                    $target = 'dashboard';
                } elseif ($staff['role'] === 'agency_admin') {
                    $target = 'agency_dashboard';
                } elseif ($staff['role'] === 'agent') {
                    $target = 'agent_portal';
                } else {
                    $target = 'mechanic_portal';
                }
                $this->redirect("?view=$target", 'success', "Welcome back, " . $staff['first_name']);
            }

            // 2. Check Client
            $stmt = $this->pdo->prepare("SELECT * FROM clients WHERE email = ?");
            $stmt->execute([$email]);
            $client = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($client && password_verify($pass, $client['password_hash'])) {
                // If client belongs to an agency that is not active, block unless global
                if (!empty($client['agency_id'])) {
                    $ag = $this->getAgencyById($client['agency_id']);
                    if ($ag && $ag['status'] !== 'active') {
                        $this->redirect($currentUrl, 'error', "This client's agency is not active.");
                    }
                }
                $_SESSION['user'] = $client;
                $_SESSION['user_type'] = 'client';
                $_SESSION['user']['role'] = 'client'; // normalize role for frontend
                $this->redirect("?view=browse", 'success', "Welcome, " . $client['first_name']);
            }

            $this->redirect($currentUrl, 'error', "Invalid email or password. Please try again.");
        }
        // --- REGISTRATION (Clients Only) ---
        elseif ($action === 'register') {
            $email = $_POST['email'];
            if ($this->emailExists($email)) { 
                $this->error = "Error: This email is already registered!";
                return;
            } elseif ($this->phoneExists($_POST['phone'])) {
                $this->error = "Error: This phone number is already registered!";
                return;
            } elseif ($this->driverLicenseExists($_POST['license'])) {
                $this->error = "Error: This driver license is already registered.";
                return;
            } else {
                $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
                $stmt = $this->pdo->prepare("INSERT INTO clients (first_name, last_name, email, phone, driver_license, password_hash) VALUES (?,?,?,?,?,?)");
                $stmt->execute([$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['license'], $hash]);
                $this->redirect("?view=login", 'success', "Registration Successful! Please login.");
            }
        }
        
        elseif ($action === 'logout') { 
            session_destroy(); 
            header("Location: ?view=browse"); 
            exit; 
        }

        // --- CLIENT ACTIONS ---
        elseif ($action === 'update_profile' && $this->isClient()) {
            $uid = $_SESSION['user']['client_id'];
            
            // Check for email/phone uniqueness
            if ($this->emailExists($_POST['email'], $uid)) {
                $this->redirect($currentUrl, 'error', "This email is already in use. Please use a different email.");
            } elseif ($this->phoneExists($_POST['phone'], $uid)) {
                $this->redirect($currentUrl, 'error', "This phone number is already in use. Please use a different phone number.");
            } elseif ($this->driverLicenseExists($_POST['license'], $uid)) {
                $this->redirect($currentUrl, 'error', "This driver license is already in use.");
            }
            
            $sql = "UPDATE clients SET first_name=?, last_name=?, email=?, phone=?, driver_license=? WHERE client_id=?";
            $params = [$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['license'], $uid];
            
            if (!empty($_POST['password'])) {
                $sql = "UPDATE clients SET first_name=?, last_name=?, email=?, phone=?, driver_license=?, password_hash=? WHERE client_id=?";
                $params = [$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['license'], password_hash($_POST['password'], PASSWORD_DEFAULT), $uid];
            }
            $this->pdo->prepare($sql)->execute($params);
            $_SESSION['user'] = $this->pdo->query("SELECT * FROM clients WHERE client_id=$uid")->fetch(PDO::FETCH_ASSOC);
            $_SESSION['user']['role'] = 'client';
            $this->redirect($currentUrl, 'success', "Profile updated.");
        }

        elseif ($action === 'book_car' && $this->isClient()) {
            if ($_POST['start_date'] < date('Y-m-d')) {
                $this->redirect($currentUrl, 'error', "Start date cannot be in the past.");
            } elseif ($_POST['end_date'] < $_POST['start_date']) { 
                $this->redirect($currentUrl, 'error', "Return date cannot be before start date.");
            } else {
                $car_id = null;
                $daily_price = 0;

                // Case 1: Booking by Brand/Model (Showroom)
                if (!empty($_POST['brand']) && !empty($_POST['model'])) {
                    // Find an available car of this model
                    $stmt = $this->pdo->prepare("SELECT car_id, daily_price FROM cars WHERE brand=? AND model=? AND status='available' LIMIT 1");
                    $stmt->execute([$_POST['brand'], $_POST['model']]);
                    $car = $stmt->fetch();
                    
                    if (!$car) {
                        $this->redirect($currentUrl, 'error', "Sorry, this model is no longer available.");
                    }
                    $car_id = $car['car_id'];
                    $daily_price = $car['daily_price'];
                } 
                // Case 2: Booking by ID (Fallback)
                elseif (!empty($_POST['car_id'])) {
                    $car_id = $_POST['car_id'];
                    $c = $this->pdo->query("SELECT daily_price FROM cars WHERE car_id=".$car_id)->fetch();
                    $daily_price = $c['daily_price'];
                } else {
                    $this->redirect($currentUrl, 'error', "Invalid car selection.");
                }

                $days = (strtotime($_POST['end_date']) - strtotime($_POST['start_date'])) / 86400 + 1;
                $total = $days * $daily_price;
                
                // Status is 'pending' initially
                $this->pdo->prepare("INSERT INTO rentals (client_id, car_id, start_date, end_date, total_price, status) VALUES (?,?,?,?,?, 'pending')")
                     ->execute([$_SESSION['user']['client_id'], $car_id, $_POST['start_date'], $_POST['end_date'], $total]);
                
                // Mark car as reserved so it disappears from 'available' list instantly
                $this->pdo->prepare("UPDATE cars SET status='reserved' WHERE car_id = ?")->execute([$car_id]);
                
                $this->redirect($currentUrl, 'success', "Booking request sent to Agent.");
            }
        }

        elseif ($action === 'cancel_rental' && $this->isClient()) {
            $rental_id = $_POST['rental_id'];
            $client_id = $_SESSION['user']['client_id'];
            
            // Verify the rental belongs to this client and is pending
            // Also fetch car_id needed for releasing the car
            $rental = $this->pdo->prepare("SELECT status, car_id FROM rentals WHERE rental_id=? AND client_id=?");
            $rental->execute([$rental_id, $client_id]);
            $rentalData = $rental->fetch(PDO::FETCH_ASSOC);
            
            if (!$rentalData) {
                $this->redirect($currentUrl, 'error', "Rental not found or you don't have permission to cancel it.");
            } elseif ($rentalData['status'] !== 'pending') {
                $this->redirect($currentUrl, 'error', "You can only cancel pending rental requests.");
            } else {
                // Mark rental as cancelled
                $this->pdo->prepare("UPDATE rentals SET status='cancelled' WHERE rental_id=? AND client_id=?")
                     ->execute([$rental_id, $client_id]);
                     
                // CRITICAL FIX: Release the car back to the showroom
                $this->pdo->prepare("UPDATE cars SET status='available' WHERE car_id = ?")->execute([$rentalData['car_id']]);
                
                $this->redirect($currentUrl, 'success', "Rental request cancelled successfully.");
            }
        }

        elseif ($action === 'submit_review' && $this->isClient()) {
            $rental_id = $_POST['rental_id'];
            $rating = intval($_POST['rating']);
            $comment = trim($_POST['comment']);
            $client_id = $_SESSION['user']['client_id'];

            // 1. Verify rental belongs to client and is completed
            $rental = $this->pdo->prepare("SELECT rental_id FROM rentals WHERE rental_id=? AND client_id=? AND status='completed'");
            $rental->execute([$rental_id, $client_id]);
            
            if (!$rental->fetch()) {
                $this->redirect($currentUrl, 'error', "Invalid rental or rental not completed.");
            }

            // 2. Check if already reviewed
            $check = $this->pdo->prepare("SELECT review_id FROM reviews WHERE rental_id=?");
            $check->execute([$rental_id]);
            if ($check->fetch()) {
                $this->redirect($currentUrl, 'error', "You have already reviewed this rental.");
            }

            // 3. Insert Review
            $this->pdo->prepare("INSERT INTO reviews (rental_id, rating, comment) VALUES (?,?,?)")
                 ->execute([$rental_id, $rating, $comment]);

            $this->redirect($currentUrl, 'success', "Thank you for your feedback! ⭐");
        }

        // --- ADMIN / AGENT ACTIONS ---
        elseif (($action === 'add_user' || $action === 'edit_user') && ($this->isAdmin() || $this->isAgentOrAdmin() || $this->isAgencyAdmin())) {
            $role = $_POST['role'];
            $user_id = isset($_POST['user_id']) ? $_POST['user_id'] : null;
            $is_edit = ($action === 'edit_user' && $user_id);
            
            // Only global admin can create global admin accounts
            if ($this->isAgencyAdmin() && $role === 'admin') {
                $this->redirect($currentUrl, 'error', "Agency Admin cannot create a global Admin.");
            }

            // Agency Admins cannot manage clients at all (strict separation)
            if ($this->isAgencyAdmin()) {
                if ($role === 'client') {
                    $this->redirect($currentUrl, 'error', "Agency Admin cannot manage clients. Clients can only request rentals through the platform.");
                }
                // Agency admins can only manage staff (agent/mechanic) within their own agency
                if ($role !== 'agent' && $role !== 'mechanic') {
                    $this->redirect($currentUrl, 'error', "Agency Admin can only manage agents and mechanics.");
                }
            }
            
            // Check for email/phone uniqueness
            $emailToCheck = $_POST['email'];
            $phoneToCheck = $_POST['phone'];
            $excludeClient = ($role === 'client' && $is_edit) ? $user_id : null;
            $excludeStaff = ($role !== 'client' && $is_edit) ? $user_id : null;

            if ($this->emailExists($emailToCheck, $excludeClient, $excludeStaff)) {
                $this->error = "Error: This email is already used by another staff member or client!";
                return;
            }
            if ($this->phoneExists($phoneToCheck, $excludeClient, $excludeStaff)) {
                $this->error = "Error: This phone number is already used!";
                return;
            }
            
            // Check for driver license uniqueness (Clients only)
            if ($role === 'client') {
                if ($this->driverLicenseExists($_POST['license'], $is_edit ? $user_id : null)) {
                    $this->redirect($currentUrl, 'error', "This driver license is already in use.");
                }
            }
            
            if ($is_edit) {
                // Update existing user
                if ($role === 'client') {
                    $sql = "UPDATE clients SET first_name=?, last_name=?, email=?, phone=?, driver_license=? WHERE client_id=?";
                    $params = [$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['license'], $user_id];
                    if (!empty($_POST['password'])) {
                        $sql = "UPDATE clients SET first_name=?, last_name=?, email=?, phone=?, driver_license=?, password_hash=? WHERE client_id=?";
                        $params = [$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['license'], password_hash($_POST['password'], PASSWORD_DEFAULT), $user_id];
                    }
                    $this->pdo->prepare($sql)->execute($params);
                } else {
                    // Staff update; ensure Agency Admins can only edit staff within their agency
                    if ($this->isAgencyAdmin()) {
                        $row = $this->pdo->query("SELECT agency_id FROM staff WHERE staff_id=" . intval($user_id))->fetch(PDO::FETCH_ASSOC);
                        if (!$row || $row['agency_id'] != ($_SESSION['user']['agency_id'] ?? null)) {
                            $this->redirect($currentUrl, 'error', "You cannot edit staff outside your agency.");
                        }
                    }
                    $sql = "UPDATE staff SET first_name=?, last_name=?, email=?, phone=?, role=? WHERE staff_id=?";
                    $params = [$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['role'], $user_id];
                    if (!empty($_POST['password'])) {
                        $sql = "UPDATE staff SET first_name=?, last_name=?, email=?, phone=?, role=?, password_hash=? WHERE staff_id=?";
                        $params = [$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['role'], password_hash($_POST['password'], PASSWORD_DEFAULT), $user_id];
                    }
                    $this->pdo->prepare($sql)->execute($params);
                }
                $this->redirect($currentUrl, 'success', "User updated successfully.");
            } else {
                // Add new user
                $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
                if ($role === 'client') {
                     $this->pdo->prepare("INSERT INTO clients (first_name, last_name, email, phone, driver_license, password_hash) VALUES (?,?,?,?,?,?)")
                        ->execute([$_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['license'], $hash]);
                } else {
                     // If Agency Admin creates staff, set agency_id to their agency
                     $agencyId = null;
                     if ($this->isAgencyAdmin()) {
                         $agencyId = $_SESSION['user']['agency_id'] ?? null;
                     } elseif ($this->isAdmin() && !empty($_POST['agency_id'])) {
                         $agencyId = intval($_POST['agency_id']);
                     }
                     $this->pdo->prepare("INSERT INTO staff (agency_id, first_name, last_name, email, phone, role, password_hash) VALUES (?,?,?,?,?,?,?)")
                        ->execute([$agencyId, $_POST['fname'], $_POST['lname'], $_POST['email'], $_POST['phone'], $_POST['role'], $hash]);
                }
                $this->redirect($currentUrl, 'success', "User created successfully.");
            }
        }

        elseif ($action === 'delete_user' && ($this->isAdmin() || $this->isAgencyAdmin())) {
            $user_id = $_POST['user_id'];
            $user_type = $_POST['user_type']; // 'client' or 'staff'

            // Agency Admins can only delete their own staff, never clients
            if ($this->isAgencyAdmin()) {
                if ($user_type !== 'staff') {
                    $this->redirect($currentUrl, 'error', "Agency Admin cannot delete clients.");
                }
                $row = $this->pdo->prepare("SELECT agency_id FROM staff WHERE staff_id=?");
                $row->execute([$user_id]);
                $staffRow = $row->fetch(PDO::FETCH_ASSOC);
                if (!$staffRow || intval($staffRow['agency_id']) !== intval($_SESSION['user']['agency_id'] ?? 0)) {
                    $this->redirect($currentUrl, 'error', "You can only delete staff within your own agency.");
                }
                $this->pdo->prepare("DELETE FROM staff WHERE staff_id=?")->execute([$user_id]);
            } else {
                if ($user_type === 'client') {
                    $this->pdo->prepare("DELETE FROM clients WHERE client_id=?")->execute([$user_id]);
                } else {
                    $this->pdo->prepare("DELETE FROM staff WHERE staff_id=?")->execute([$user_id]);
                }
            }
            $this->redirect($currentUrl, 'success', "User deleted successfully.");
        }

        // --- AGENCY DECISION (Super Admin only) ---
        if ($action === 'agency_decision' && $this->isAdmin()) {
            $agencyId = intval($_POST['agency_id'] ?? 0);
            $decision = $_POST['decision'] ?? 'reject';
            if ($decision === 'approve') {
                $contractCost = floatval($_POST['contract_cost'] ?? 0);
                if ($agencyId > 0) {
                    $this->pdo->prepare("UPDATE agencies SET status='active', contract_cost=? WHERE id=?")->execute([$contractCost, $agencyId]);
                    $this->redirect($currentUrl, 'success', "Agency approved with contract cost: $" . number_format($contractCost, 2));
                } else {
                    $this->redirect($currentUrl, 'error', "Invalid agency ID.");
                }
            } else {
                // Reject: DELETE the agency and all related data from database
                try {
                    $this->pdo->beginTransaction();
                    
                    // Delete all rentals for cars in this agency
                    $this->pdo->prepare("DELETE FROM rentals WHERE car_id IN (SELECT car_id FROM cars WHERE agency_id=?)")->execute([$agencyId]);
                    
                    // Delete all maintenance records for cars in this agency
                    $this->pdo->prepare("DELETE FROM maintenance WHERE car_id IN (SELECT car_id FROM cars WHERE agency_id=?)")->execute([$agencyId]);
                    
                    // Delete all cars in this agency
                    $this->pdo->prepare("DELETE FROM cars WHERE agency_id=?")->execute([$agencyId]);
                    
                    // Delete all staff in this agency
                    $this->pdo->prepare("DELETE FROM staff WHERE agency_id=?")->execute([$agencyId]);
                    
                    // Delete all clients in this agency (if any)
                    $this->pdo->prepare("DELETE FROM clients WHERE agency_id=?")->execute([$agencyId]);
                    
                    // Finally delete the agency itself
                    $this->pdo->prepare("DELETE FROM agencies WHERE id=?")->execute([$agencyId]);
                    
                    $this->pdo->commit();
                    $this->redirect($currentUrl, 'success', "Agency rejected and deleted from database.");
                } catch (Exception $e) {
                    $this->pdo->rollBack();
                    $this->redirect($currentUrl, 'error', "Failed to reject agency: " . $e->getMessage());
                }
            }
        }

        elseif (($action === 'add_car' || $action === 'edit_car') && ($this->isAdmin() || $this->isAgencyAdmin())) {
            $mileage = isset($_POST['mileage']) ? intval($_POST['mileage']) : 0;
            $is_edit = ($action === 'edit_car' && isset($_POST['car_id']));
            
            if ($is_edit) {
                if ($this->licensePlateExists($_POST['plate'], $_POST['car_id'])) {
                    $this->redirect($currentUrl, 'error', "This license plate is already in use.");
                }
                // If agency admin, ensure the car belongs to their agency
                if ($this->isAgencyAdmin()) {
                    $carRow = $this->pdo->query("SELECT agency_id FROM cars WHERE car_id=" . intval($_POST['car_id']))->fetch(PDO::FETCH_ASSOC);
                    if (!$carRow || $carRow['agency_id'] != ($_SESSION['user']['agency_id'] ?? null)) {
                        $this->redirect($currentUrl, 'error', "You cannot edit cars outside your agency.");
                    }
                }
                $this->pdo->prepare("UPDATE cars SET brand=?, model=?, year=?, license_plate=?, daily_price=?, color=?, mileage=? WHERE car_id=?")
                    ->execute([$_POST['brand'], $_POST['model'], $_POST['year'], $_POST['plate'], $_POST['price'], $_POST['color'], $mileage, $_POST['car_id']]);
                $this->redirect($currentUrl, 'success', "Car updated successfully.");
            } else {
                if ($this->licensePlateExists($_POST['plate'])) {
                    $this->redirect($currentUrl, 'error', "This license plate is already in use.");
                }
                // If Agency Admin, tag the car with their agency_id
                $agencyId = null;
                if ($this->isAgencyAdmin()) $agencyId = $_SESSION['user']['agency_id'] ?? null;
                $this->pdo->prepare("INSERT INTO cars (agency_id, brand, model, year, license_plate, daily_price, color, mileage) VALUES (?,?,?,?,?,?,?,?)")
                    ->execute([$agencyId, $_POST['brand'], $_POST['model'], $_POST['year'], $_POST['plate'], $_POST['price'], $_POST['color'], $mileage]);
                $this->redirect($currentUrl, 'success', "Car added to fleet.");
            }
        }

        elseif ($action === 'delete_car' && ($this->isAdmin() || $this->isAgencyAdmin())) {
            $car_id = $_POST['car_id'];
            // If agency admin, ensure car belongs to their agency
            if ($this->isAgencyAdmin()) {
                $carRow = $this->pdo->query("SELECT agency_id FROM cars WHERE car_id=" . intval($car_id))->fetch(PDO::FETCH_ASSOC);
                if (!$carRow || $carRow['agency_id'] != ($_SESSION['user']['agency_id'] ?? null)) {
                    $this->redirect($currentUrl, 'error', "You cannot delete cars outside your agency.");
                }
            }
            // Check if car is currently rented
            $rental_check = $this->pdo->query("SELECT COUNT(*) FROM rentals WHERE car_id=" . intval($car_id) . " AND status IN ('pending', 'ongoing')")->fetchColumn();
            if ($rental_check > 0) {
                $this->redirect($currentUrl, 'error', "Cannot delete car: It has active or pending rentals.");
            } else {
                $this->pdo->prepare("DELETE FROM cars WHERE car_id=?")->execute([$car_id]);
                $this->redirect($currentUrl, 'success', "Car removed from fleet.");
            }
        }

        elseif ($action === 'agent_decision' && ($this->isAgent() || $this->isAgencyAdmin())) {
            $rental_id = $_POST['rental_id'];
            $car_id = $_POST['car_id'] ?? null;
            $decision = $_POST['decision'] ?? '';

            // If agency admin, ensure the rental's car belongs to their agency
            if ($this->isAgencyAdmin()) {
                $r = $this->pdo->query("SELECT r.*, c.agency_id FROM rentals r JOIN cars c ON r.car_id=c.car_id WHERE r.rental_id=" . intval($rental_id))->fetch(PDO::FETCH_ASSOC);
                if ($r['agency_id'] != ($_SESSION['user']['agency_id'] ?? null)) {
                    $this->redirect($currentUrl, 'error', "You cannot manage rentals outside your agency.");
                }
            }

            if ($decision === 'approve') {
                $this->pdo->prepare("UPDATE rentals SET status='ongoing', staff_id=? WHERE rental_id=?")->execute([$_SESSION['user']['staff_id'], $rental_id]);
                // Mark car as rented
                if ($car_id) {
                    $this->pdo->prepare("UPDATE cars SET status='rented' WHERE car_id=?")->execute([$car_id]);
                }
                $this->redirect($currentUrl, 'success', "Rental approved! Car is now marked as rented.");

            } elseif ($decision === 'reject') {
                $this->pdo->prepare("UPDATE rentals SET status='rejected', staff_id=? WHERE rental_id=?")->execute([$_SESSION['user']['staff_id'], $rental_id]);
                // Ensure car is available just in case (RESTORE VISIBILITY)
                if ($car_id) {
                    $this->pdo->prepare("UPDATE cars SET status='available' WHERE car_id=?")->execute([$car_id]);
                }
                $this->redirect($currentUrl, 'success', "Rental request rejected.");

            } elseif ($decision === 'return') {
                $this->pdo->prepare("UPDATE rentals SET status='completed' WHERE rental_id=?")->execute([$rental_id]);
                if ($car_id) {
                    $this->pdo->prepare("UPDATE cars SET status='available' WHERE car_id=?")->execute([$car_id]);
                }
                $this->redirect($currentUrl, 'success', "Car returned successfully! Rental marked as completed.");
            }
        }

        // Manual rent disabled - Agency Admins and Agents can ONLY approve/reject incoming rental requests
        // Manual_rent action removed per requirements: no staff should create rentals on behalf of clients

        elseif ($action === 'return_car' && ($this->isAgentOrAdmin() || $this->isAgencyAdmin())) {
            // If agency admin, ensure the rental's car belongs to their agency
            if ($this->isAgencyAdmin()) {
                $r = $this->pdo->query("SELECT r.*, c.agency_id FROM rentals r JOIN cars c ON r.car_id=c.car_id WHERE r.rental_id=" . intval($_POST['rental_id']))->fetch(PDO::FETCH_ASSOC);
                if ($r['agency_id'] != ($_SESSION['user']['agency_id'] ?? null)) {
                    $this->redirect($currentUrl, 'error', "You cannot process returns outside your agency.");
                }
            }
            // Trigger automatically sets car to available
            $this->pdo->prepare("UPDATE rentals SET status='completed' WHERE rental_id=?")->execute([$_POST['rental_id']]);
            
            // Process payment (Simulated)
            $r = $this->pdo->query("SELECT total_price FROM rentals WHERE rental_id=".$_POST['rental_id'])->fetch();
            $this->pdo->prepare("INSERT INTO payments (rental_id, amount, method, status) VALUES (?, ?, 'credit_card', 'paid')")
                 ->execute([$_POST['rental_id'], $r['total_price']]);

            $this->redirect($currentUrl, 'success', "Car returned & Payment Recorded.");
        }

        elseif ($action === 'mechanic_update' && $this->isMechanicOrAdmin()) {
            if ($_POST['type'] === 'send_to_maintenance') {
                $car_id = $_POST['car_id'];

                // Check if car is currently rented (ongoing status)
                $carStatus = $this->pdo->query("SELECT status FROM cars WHERE car_id=".$car_id)->fetch();
                if ($carStatus && $carStatus['status'] === 'rented') {
                    $this->redirect($currentUrl, 'error', "Cannot send car to maintenance while it is rented (ongoing rental).");
                }
                
                // CHECK FOR PENDING RENTALS
                $pendingRental = $this->pdo->prepare("SELECT rental_id FROM rentals WHERE car_id = ? AND status = 'pending'");
                $pendingRental->execute([$car_id]);
                $rental = $pendingRental->fetch();

                if ($rental) {
                    // 1. Automatically Reject the Rental
                    $this->pdo->prepare("UPDATE rentals SET status = 'rejected' WHERE rental_id = ?")->execute([$rental['rental_id']]);
                }

                $this->pdo->prepare("UPDATE cars SET status='maintenance' WHERE car_id=?")->execute([$car_id]);
                // Add to queue using maintenance table (cost=0 means queue item, performed_by='' means waiting)
                $check = $this->pdo->query("SELECT maintenance_id FROM maintenance WHERE car_id=".$car_id." AND cost=0 AND (performed_by='' OR performed_by IS NULL)")->fetch();
                if (!$check) {
                    $notes = !empty($_POST['notes']) ? $_POST['notes'] : 'Needs maintenance';
                    $this->pdo->prepare("INSERT INTO maintenance (car_id, description, cost, maintenance_date, performed_by) VALUES (?,?,0,CURDATE(),'')")
                         ->execute([$car_id, $notes]);
                }
                $this->redirect($currentUrl, 'success', "Car added to maintenance queue.");
            } elseif ($_POST['type'] === 'finish_maintenance') {
                // Update existing queue record or create new one
                $queueItem = $this->pdo->query("SELECT maintenance_id FROM maintenance WHERE car_id=".$_POST['car_id']." AND cost=0")->fetch();
                if ($queueItem) {
                    $this->pdo->prepare("UPDATE maintenance SET description=?, cost=?, performed_by=? WHERE maintenance_id=?")
                         ->execute([$_POST['description'], $_POST['cost'], $_SESSION['user']['first_name'], $queueItem['maintenance_id']]);
                } else {
                    $this->pdo->prepare("INSERT INTO maintenance (car_id, description, cost, maintenance_date, performed_by) VALUES (?,?,?,CURDATE(),?)")
                         ->execute([$_POST['car_id'], $_POST['description'], $_POST['cost'], $_SESSION['user']['first_name']]);
                }
                $this->pdo->prepare("UPDATE cars SET status='available' WHERE car_id=?")->execute([$_POST['car_id']]);
                $this->redirect($currentUrl, 'success', "Maintenance completed and car is available.");
            } elseif ($_POST['type'] === 'start_repair') {
                $this->pdo->prepare("UPDATE maintenance SET performed_by=? WHERE maintenance_id=?")
                     ->execute([$_SESSION['user']['first_name'], $_POST['maintenance_id']]);
                $this->redirect($currentUrl, 'success', "Repair started.");
            }
        }
        
        // --- MANAGE AGENCIES (Super Admin only) ---
        elseif ($action === 'edit_agency' && $this->isAdmin()) {
            $agency_id = intval($_POST['agency_id']);
            $name = trim($_POST['name'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $address = trim($_POST['address'] ?? ''); // Address
            $contract_cost = floatval($_POST['contract_cost'] ?? 0);
            
            if (!$name || !$phone || !$address) {
                $this->redirect($currentUrl, 'error', "Agency name, phone, and address are required.");
            }
            
            // Check for phone uniqueness (excluding current agency)
            $checkPhone = $this->pdo->prepare("SELECT id FROM agencies WHERE phone=? AND id!=?");
            $checkPhone->execute([$phone, $agency_id]);
            if ($checkPhone->fetch()) {
                $this->redirect($currentUrl, 'error', "This phone is already in use by another agency.");
            }
            
            // Note: We use address from POST
            $this->pdo->prepare("UPDATE agencies SET name=?, phone=?, address=?, contract_cost=? WHERE id=?")->execute([$name, $phone, $address, $contract_cost, $agency_id]);
            $this->redirect($currentUrl, 'success', "Agency updated successfully.");
        }

        elseif ($action === 'delete_agency' && $this->isAdmin()) {
            $agency_id = intval($_POST['agency_id']);
            
            try {
                $this->pdo->beginTransaction();
                
                // Delete all rentals for cars in this agency (even active/pending)
                $this->pdo->prepare("DELETE FROM rentals WHERE car_id IN (SELECT car_id FROM cars WHERE agency_id=?)")->execute([$agency_id]);
                
                // Delete all maintenance records for cars in this agency
                $this->pdo->prepare("DELETE FROM maintenance WHERE car_id IN (SELECT car_id FROM cars WHERE agency_id=?)")->execute([$agency_id]);
                
                // Delete all cars in this agency
                $this->pdo->prepare("DELETE FROM cars WHERE agency_id=?")->execute([$agency_id]);
                
                // Delete all staff in this agency
                $this->pdo->prepare("DELETE FROM staff WHERE agency_id=?")->execute([$agency_id]);
                
                // Delete all clients in this agency (if any)
                $this->pdo->prepare("DELETE FROM clients WHERE agency_id=?")->execute([$agency_id]);
                
                // Finally delete the agency itself
                $this->pdo->prepare("DELETE FROM agencies WHERE id=?")->execute([$agency_id]);
                
                $this->pdo->commit();
                $this->redirect($currentUrl, 'success', "Agency and all related data deleted successfully.");
            } catch (Exception $e) {
                $this->pdo->rollBack();
                $this->redirect($currentUrl, 'error', "Failed to delete agency: " . $e->getMessage());
            }
        }

        // --- MANAGE CLIENTS (Super Admin only) ---
        elseif (($action === 'add_client' || $action === 'edit_client') && $this->isAdmin()) {
            $fname = trim($_POST['fname'] ?? '');
            $lname = trim($_POST['lname'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $license = trim($_POST['license'] ?? '');
            $password = $_POST['password'] ?? '';

            if (!$fname || !$lname || !$email || !$phone || !$license) {
                $this->redirect($currentUrl, 'error', "All fields are required.");
            }

            if ($action === 'add_client') {
                if (!$password) {
                    $this->redirect($currentUrl, 'error', "Password is required for new clients.");
                }
                if ($this->emailExists($email)) {
                    $this->redirect($currentUrl, 'error', "This email is already in use.");
                }
                if ($this->phoneExists($phone)) {
                    $this->redirect($currentUrl, 'error', "This phone is already in use.");
                }
                if ($this->driverLicenseExists($license)) {
                    $this->redirect($currentUrl, 'error', "This driver license is already in use.");
                }
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $this->pdo->prepare("INSERT INTO clients (first_name, last_name, email, phone, driver_license, password_hash) VALUES (?,?,?,?,?,?)")
                    ->execute([$fname, $lname, $email, $phone, $license, $hash]);
                $this->redirect($currentUrl, 'success', "Client added successfully.");
            } else {
                // edit_client
                $user_id = intval($_POST['user_id']);
                
                // FIX: Check if email/phone/license are taken by OTHER clients
                $check = $this->pdo->prepare("SELECT client_id FROM clients WHERE (email=? OR phone=? OR driver_license=?) AND client_id!=?");
                $check->execute([$email, $phone, $license, $user_id]);
                if ($check->fetch()) {
                    $this->redirect($currentUrl, 'error', "Email, Phone, or Driver License already in use by another client.");
                }
                if ($password) {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $this->pdo->prepare("UPDATE clients SET first_name=?, last_name=?, email=?, phone=?, driver_license=?, password_hash=? WHERE client_id=?")
                        ->execute([$fname, $lname, $email, $phone, $license, $hash, $user_id]);
                } else {
                    $this->pdo->prepare("UPDATE clients SET first_name=?, last_name=?, email=?, phone=?, driver_license=? WHERE client_id=?")
                        ->execute([$fname, $lname, $email, $phone, $license, $user_id]);
                }
                $this->redirect($currentUrl, 'success', "Client updated successfully.");
            }
        }

        elseif ($action === 'delete_client' && $this->isAdmin()) {
            $user_id = intval($_POST['user_id']);
            // Check if client has active rentals
            $rental_check = $this->pdo->query("SELECT COUNT(*) FROM rentals WHERE client_id=" . intval($user_id) . " AND status IN ('pending', 'ongoing')")->fetchColumn();
            if ($rental_check > 0) {
                $this->redirect($currentUrl, 'error', "Cannot delete client: They have active or pending rentals.");
            }
            $this->pdo->prepare("DELETE FROM clients WHERE client_id=?")->execute([$user_id]);
            $this->redirect($currentUrl, 'success', "Client deleted successfully.");
        }
        
        header("Location: $currentUrl"); exit;
    }

    // --- 4. HELPERS ---
    public function emailExists($email, $excludeClientId = null, $excludeStaffId = null) {
        // Check Clients
        $sql = "SELECT client_id FROM clients WHERE email = ?";
        $params = [$email];
        if ($excludeClientId) { $sql .= " AND client_id != ?"; $params[] = $excludeClientId; }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->fetch()) return true;

        // Check Staff
        $sql = "SELECT staff_id FROM staff WHERE email = ?";
        $params = [$email];
        if ($excludeStaffId) { $sql .= " AND staff_id != ?"; $params[] = $excludeStaffId; }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->fetch()) return true;

        return false;
    }
    
    public function phoneExists($phone, $excludeClientId = null, $excludeStaffId = null) {
        $params = [];
        $clauses = [];

        $sql = "SELECT 1 FROM clients WHERE phone=?";
        $params[] = $phone;
        if ($excludeClientId) { $sql .= " AND client_id != ?"; $params[] = $excludeClientId; }
        $clauses[] = $sql;

        $sql2 = "SELECT 1 FROM staff WHERE phone=?";
        $params[] = $phone;
        if ($excludeStaffId) { $sql2 .= " AND staff_id != ?"; $params[] = $excludeStaffId; }
        $clauses[] = $sql2;

        $sql3 = "SELECT 1 FROM agencies WHERE phone=?";
        $params[] = $phone;
        $clauses[] = $sql3;

        $finalSql = implode(" UNION ", $clauses);
        $c = $this->pdo->prepare($finalSql);
        $c->execute($params);
        return $c->fetchColumn();
    }

    public function isAdmin() { return isset($_SESSION['user_type']) && $_SESSION['user_type'] == 'staff' && $_SESSION['user']['role'] === 'admin'; }
    public function isAgentOrAdmin() { return isset($_SESSION['user_type']) && $_SESSION['user_type'] == 'staff' && in_array($_SESSION['user']['role'], ['admin','agent']); }
    public function isMechanicOrAdmin() { return isset($_SESSION['user_type']) && $_SESSION['user_type'] == 'staff' && in_array($_SESSION['user']['role'], ['admin','mechanic','agency_admin']); }
    public function isClient() { return isset($_SESSION['user_type']) && $_SESSION['user_type'] == 'client'; }
    public function isAgent() { return isset($_SESSION['user_type']) && $_SESSION['user']['role'] === 'agent'; }
    public function isAgencyAdmin() { return isset($_SESSION['user_type']) && $_SESSION['user_type'] == 'staff' && $_SESSION['user']['role'] === 'agency_admin'; }

    // Agency Getters
    public function getAgencies($status = null) {
        if ($status) {
            $stmt = $this->pdo->prepare("SELECT * FROM agencies WHERE status=? ORDER BY created_at DESC");
            $stmt->execute([$status]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        // Default: hide rejected agencies from main listing (they are effectively "trashed")
        return $this->pdo->query("SELECT * FROM agencies WHERE status!='rejected' ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getPendingAgencies() { return $this->getAgencies('pending'); }
    public function getActiveAgencies() { return $this->getAgencies('active'); }
    
    public function getStaffById($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM staff WHERE staff_id=?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function getAgencyById($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM agencies WHERE id=?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getAgencyStaff($agencyId) {
        $stmt = $this->pdo->prepare("SELECT * FROM staff WHERE agency_id=? ORDER BY first_name");
        $stmt->execute([$agencyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAgencyCars($agencyId, $onlyAvailable = false) {
        if ($onlyAvailable) {
            $stmt = $this->pdo->prepare("SELECT * FROM cars WHERE agency_id=? AND status='available' ORDER BY car_id DESC");
            $stmt->execute([$agencyId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $stmt = $this->pdo->prepare("SELECT * FROM cars WHERE agency_id=? ORDER BY car_id DESC");
        $stmt->execute([$agencyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAgencyClients($agencyId) {
        $stmt = $this->pdo->prepare("SELECT * FROM clients WHERE agency_id=? ORDER BY first_name");
        $stmt->execute([$agencyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Verify if a staff belongs to an agency
    public function staffBelongsToAgency($staffId, $agencyId) {
        $r = $this->pdo->prepare("SELECT agency_id FROM staff WHERE staff_id=?");
        $r->execute([$staffId]);
        $row = $r->fetch(PDO::FETCH_ASSOC);
        return $row && intval($row['agency_id']) === intval($agencyId);
    }

    // Emoji generator since DB doesn't have it anymore
    public function getCarEmoji($brand) {
        $map = ['Tesla'=>'⚡', 'Toyota'=>'🚗', 'Ford'=>'🚙', 'Dacia'=>'🚕', 'Peugeot'=>'🦁', 'Renault'=>'🚘'];
        foreach($map as $k=>$v) if(strpos($brand, $k)!==false) return $v;
        return '🚗';
    }

    // Data Getters (Updated for new Schema)
    public function getAllUsers() { 
        // Union for Admin Display
        return $this->pdo->query("
            SELECT client_id as id, first_name, last_name, email, phone, 'client' as role, driver_license as extra FROM clients 
            UNION 
            SELECT staff_id as id, first_name, last_name, email, phone, role, '' as extra FROM staff
            ORDER BY role DESC
        ")->fetchAll(PDO::FETCH_ASSOC); 
    }
    public function getClients() { return $this->pdo->query("SELECT *, client_id as user_id, driver_license as license_number FROM clients ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC); }
    public function getAllCars() { return $this->pdo->query("SELECT * FROM cars ORDER BY car_id DESC")->fetchAll(PDO::FETCH_ASSOC); }
    public function getAvailableCars() { return $this->pdo->query("SELECT * FROM cars WHERE status='available'")->fetchAll(PDO::FETCH_ASSOC); }
    
    public function getShowroomCars($f_brand = null, $f_price = null) {
        $sql = "SELECT * FROM cars WHERE status='available'";
        $params = [];
        
        if (!empty($f_brand)) {
             $sql .= " AND (brand LIKE ? OR model LIKE ?)"; 
             $params[] = "%".$f_brand."%"; 
             $params[] = "%".$f_brand."%";
        }
        
        if (!empty($f_price)) {
            $sql .= " AND daily_price <= ?"; // Using daily_price as per DB schema
            $params[] = $f_price;
        }
        
        $sql .= " ORDER BY car_id DESC";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getMaintenanceLogs() { 
        return $this->pdo->query("SELECT m.*, c.brand, c.model, m.maintenance_date as log_date, m.performed_by as mechanic_name 
            FROM maintenance m JOIN cars c ON m.car_id=c.car_id ORDER BY m.maintenance_date DESC")->fetchAll(PDO::FETCH_ASSOC); 
    }
    
    // Maintenance logs filtered by agency (for Agency Admin dashboard)
    public function getAgencyMaintenanceLogs($agencyId) {
        $stmt = $this->pdo->prepare("
            SELECT 
                m.*,
                c.brand,
                c.model,
                c.license_plate,
                c.status AS car_status
            FROM maintenance m
            JOIN cars c ON m.car_id = c.car_id
            WHERE c.agency_id = ?
            ORDER BY m.maintenance_date DESC
            LIMIT 30
        ");
        $stmt->execute([$agencyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getAllRentals() { 
        return $this->pdo->query("SELECT r.*, c.brand, c.model, cl.first_name, cl.last_name 
            FROM rentals r JOIN cars c ON r.car_id=c.car_id JOIN clients cl ON r.client_id=cl.client_id 
            ORDER BY r.rental_id DESC")->fetchAll(PDO::FETCH_ASSOC); 
    }
    
    public function getPendingRentals($agencyId = null) { 
        // FIX: Enforce agency isolation for non-admins if agencyId is not provided
        if (!$agencyId && !$this->isAdmin() && isset($_SESSION['user']['agency_id'])) {
            $agencyId = $_SESSION['user']['agency_id'];
        }

        $sql = "SELECT r.*, c.brand, c.model, cl.first_name, cl.last_name, cl.phone 
            FROM rentals r JOIN cars c ON r.car_id=c.car_id JOIN clients cl ON r.client_id=cl.client_id 
            WHERE r.status='pending'";
        if ($agencyId) $sql .= " AND c.agency_id = " . intval($agencyId);
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); 
    }
    
    public function getActiveRentals($agencyId = null) { 
        // FIX: Enforce agency isolation for non-admins if agencyId is not provided
        if (!$agencyId && !$this->isAdmin() && isset($_SESSION['user']['agency_id'])) {
            $agencyId = $_SESSION['user']['agency_id'];
        }

        $sql = "SELECT r.*, c.brand, c.model, cl.first_name, cl.last_name 
            FROM rentals r JOIN cars c ON r.car_id=c.car_id JOIN clients cl ON r.client_id=cl.client_id 
            WHERE r.status='ongoing'";
        if ($agencyId) $sql .= " AND c.agency_id = " . intval($agencyId);
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); 
    }
    
    public function getMyRentals($id) { 
        // Updated to include review_id to check if feedback exists
        return $this->pdo->query("SELECT r.*, c.brand, c.model, rv.review_id 
            FROM rentals r 
            JOIN cars c ON r.car_id=c.car_id 
            LEFT JOIN reviews rv ON r.rental_id = rv.rental_id
            WHERE r.client_id=$id 
            ORDER BY r.rental_id DESC")->fetchAll(PDO::FETCH_ASSOC); 
    }

    // Reviews Getters
    public function getAllReviews() {
        return $this->pdo->query("
            SELECT rv.*, r.start_date, r.end_date, c.brand, c.model, cl.first_name, cl.last_name, a.name as agency_name
            FROM reviews rv
            JOIN rentals r ON rv.rental_id = r.rental_id
            JOIN cars c ON r.car_id = c.car_id
            JOIN clients cl ON r.client_id = cl.client_id
            LEFT JOIN agencies a ON c.agency_id = a.id
            ORDER BY rv.created_at DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAgencyReviews($agencyId) {
        $stmt = $this->pdo->prepare("
            SELECT rv.*, r.start_date, r.end_date, c.brand, c.model, cl.first_name, cl.last_name
            FROM reviews rv
            JOIN rentals r ON rv.rental_id = r.rental_id
            JOIN cars c ON r.car_id = c.car_id
            JOIN clients cl ON r.client_id = cl.client_id
            WHERE c.agency_id = ?
            ORDER BY rv.created_at DESC
        ");
        $stmt->execute([$agencyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Car Queue using maintenance table (cost=0 means queue item)
    public function getCarQueue() { 
        return $this->pdo->query("
            SELECT c.*, m.maintenance_id, m.description as notes, m.maintenance_date as added_at,
                   CASE 
                       WHEN m.cost = 0 AND (m.performed_by = '' OR m.performed_by IS NULL) THEN 'waiting'
                       WHEN m.cost = 0 AND m.performed_by != '' AND m.performed_by IS NOT NULL THEN 'in_progress'
                       ELSE 'completed'
                   END as queue_status
            FROM cars c 
            INNER JOIN maintenance m ON c.car_id = m.car_id 
            WHERE c.status = 'maintenance' AND m.cost = 0
            ORDER BY m.maintenance_date ASC
        ")->fetchAll(PDO::FETCH_ASSOC); 
    }
    
    public function getFleetStats() {
        $total = $this->pdo->query("SELECT COUNT(*) FROM cars WHERE status='available'")->fetchColumn();
        $breakdown = $this->pdo->query("SELECT brand, COUNT(*) as count FROM cars WHERE status='available' GROUP BY brand")->fetchAll(PDO::FETCH_KEY_PAIR);
        $text = []; foreach($breakdown as $brand => $count) $text[] = "$brand: $count";
        return ['total' => $total, 'desc' => implode(', ', $text), 'breakdown' => $breakdown];
    }

    public function getAgencyRentals($agencyId) {
        $stmt = $this->pdo->prepare("SELECT r.*, c.brand, c.model, cl.first_name, cl.last_name FROM rentals r JOIN cars c ON r.car_id=c.car_id JOIN clients cl ON r.client_id=cl.client_id WHERE c.agency_id=? ORDER BY r.rental_id DESC");
        $stmt->execute([$agencyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getTotalEarnings() {
        $result = $this->pdo->query("SELECT SUM(total_price) as total FROM rentals WHERE status IN ('ongoing', 'completed')")->fetch(PDO::FETCH_ASSOC);
        return $result['total'] ? floatval($result['total']) : 0;
    }

    public function getTotalContractEarnings() {
        $result = $this->pdo->query("SELECT SUM(contract_cost) as total FROM agencies WHERE status='active'")->fetch(PDO::FETCH_ASSOC);
        return $result['total'] ? floatval($result['total']) : 0;
    }

    public function getStaff() {
        return $this->pdo->query("SELECT * FROM staff ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC);
    }
    public function driverLicenseExists($license, $excludeClientId = null) {
        $sql = "SELECT 1 FROM clients WHERE driver_license=?";
        $params = [$license];
        if ($excludeClientId) {
            $sql .= " AND client_id != ?";
            $params[] = $excludeClientId;
        }
        $c = $this->pdo->prepare($sql);
        $c->execute($params);
        return $c->fetchColumn();
    }

    public function licensePlateExists($plate, $excludeCarId = null) {
        $sql = "SELECT 1 FROM cars WHERE license_plate=?";
        $params = [$plate];
        if ($excludeCarId) {
            $sql .= " AND car_id != ?";
            $params[] = $excludeCarId;
        }
        $c = $this->pdo->prepare($sql);
        $c->execute($params);
        return $c->fetchColumn();
    }
}

$app = new CarRentalSystem();
$view = $_GET['view'] ?? 'browse';
$user = $_SESSION['user'] ?? null;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Agence Location de Voitures</title>
    <style>
        :root { 
            --bg: #0f172a; --sidebar: #1e293b; --card: #1e293b; --text: #f8fafc; --mute: #94a3b8; 
            --border: #334155; --blue: #3b82f6; --green: #10b981; --red: #ef4444; --hover: #2563eb;
        }
        .light-mode { 
            --bg: #ffffff; --sidebar: #f8fafc; --card: #ffffff; --text: #0f172a; --mute: #475569; 
            --border: #e2e8f0; --hover: #1e40af; --dark-accent: #1e293b; --dark-accent-light: #334155;
        }
        
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'Inter', system-ui, sans-serif; background: var(--bg); color: var(--text); display: flex; min-height: 100vh; transition: 0.3s ease; }
        a { text-decoration: none; color: inherit; }
        
        .sidebar { 
            width: 260px; 
            background: var(--sidebar); 
            border-right: 1px solid var(--border); 
            padding: 25px; 
            display: flex; 
            flex-direction: column; 
            position: fixed; 
            height: 100vh; 
            z-index: 50; 
            top: 0; 
            left: 0; 
            overflow-y: auto; 
            padding-bottom: 80px; 
        }
        .logo { font-size: 1.5rem; font-weight: 800; color: var(--blue); margin-bottom: 30px; text-transform: uppercase; letter-spacing: 1px; transition: all 0.2s ease; }
        .logo:hover { transform: scale(1.05); opacity: 0.8; }
        .nav-link { display: flex; align-items: center; gap: 10px; padding: 12px 15px; margin: 5px 0; border-radius: 10px; color: var(--mute); transition: 0.2s; font-weight: 500; cursor: pointer; }
        .nav-link:hover, .nav-link.active { background: rgba(59,130,246,0.1); color: var(--blue); transform: translateX(5px); }
        .user-panel { margin-bottom: 30px; padding: 15px; background: rgba(255,255,255,0.05); border-radius: 12px; text-align: center; border: 1px solid var(--border); }
        .light-mode .user-panel { background: rgba(241, 245, 249, 0.6); }
        
        .main { margin-left: 260px; padding: 40px; flex: 1; width: calc(100% - 260px); }
        
        /* ALERTS */
        .alert { padding: 15px; border-radius: 8px; margin-bottom: 25px; font-weight: 600; display: flex; align-items: center; gap: 10px; animation: fadeIn 0.3s ease; }
        .alert-error { background: rgba(239, 68, 68, 0.1); border: 1px solid var(--red); color: var(--red); }
        .alert-success { background: rgba(16, 185, 129, 0.1); border: 1px solid var(--green); color: var(--green); }
        
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 25px; margin-bottom: 25px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); }
        .light-mode .card { box-shadow: 0 2px 4px -1px rgba(0, 0, 0, 0.08), 0 1px 2px -1px rgba(0, 0, 0, 0.04); }
        h2 { margin-top: 0; color: var(--blue); font-size: 1.8rem; margin-bottom: 20px; }
        h3 { color: var(--text); margin-top: 0; }
        
        input, select, textarea { width: 100%; padding: 12px; margin: 6px 0 18px; background: var(--bg); border: 1px solid var(--border); color: var(--text); border-radius: 8px; font-size: 1rem; outline: none; }
        input:focus { border-color: var(--blue); box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.2); }
        .light-mode input, .light-mode select, .light-mode textarea { background: #ffffff; border-color: #e2e8f0; color: var(--dark-accent); }
        .light-mode input:focus, .light-mode select:focus, .light-mode textarea:focus { background: #ffffff; border-color: var(--blue); box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.15); }
        .light-mode .nav-link:hover, .light-mode .nav-link.active { background: rgba(30, 41, 59, 0.08); color: var(--dark-accent); }
        .light-mode .user-panel { background: rgba(30, 41, 59, 0.05); border-color: var(--dark-accent-light); }
        .light-mode h2 { color: var(--dark-accent); }
        .light-mode h3 { color: var(--dark-accent); }
        .light-mode th { color: var(--dark-accent-light); }
        .light-mode .card { border-color: var(--dark-accent-light); }
        
        table { width: 100%; border-collapse: separate; border-spacing: 0; }
        th, td { padding: 15px; text-align: left; border-bottom: 1px solid var(--border); }
        th { color: var(--mute); font-size: 0.8rem; text-transform: uppercase; }
        
        .btn { padding: 10px 20px; border-radius: 8px; border: none; cursor: pointer; color: white; background: var(--blue); font-size: 0.95rem; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; gap: 5px; }
        .btn:hover { opacity: 0.9; transform: translateY(-1px); }
        .btn-green { background: var(--green); } .btn-red { background: var(--red); }
        
        .badge { padding: 5px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 700; color: #fff; }
        .b-available { background: rgba(16, 185, 129, 0.2); color: var(--green); }
        .b-rented { background: rgba(59, 130, 246, 0.2); color: var(--blue); }
        .b-maintenance { background: rgba(239, 68, 68, 0.2); color: var(--red); }
        .b-ongoing { background: var(--blue); } .b-pending { background: var(--mute); } .b-cancelled { background: var(--red); }
        
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 25px; }
        
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); align-items: center; justify-content: center; z-index: 100; backdrop-filter: blur(5px); }
        .modal.active { display: flex; animation: fadeIn 0.2s ease; }
        .modal-box { background: var(--card); padding: 35px; border-radius: 16px; width: 450px; position: relative; border: 1px solid var(--border); box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1); max-height: 90vh; overflow-y: auto; position: relative ; margin: 5vh auto;}
        .light-mode .modal-box { background: #ffffff; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05); }
        .close { position: absolute; top: 20px; right: 20px; font-size: 1.5rem; cursor: pointer; color: var(--mute); }
        .modal-body { margin-bottom: 20px; }
        .modal-footer { margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--border); }

        .theme-switch { 
            padding: 15px 20px; 
            text-align: center; 
            border: 2px solid var(--blue); 
            border-radius: 12px; 
            cursor: pointer; 
            margin-top: auto; 
            font-size: 1rem; 
            font-weight: 700; 
            background: linear-gradient(135deg, var(--blue), #2563eb);
            color: white;
            transition: all 0.3s ease;
            box-shadow: 0 4px 12px rgba(59, 130, 246, 0.3);
        }
        .theme-switch:hover { 
            transform: translateY(-2px); 
            box-shadow: 0 6px 16px rgba(59, 130, 246, 0.4);
            background: linear-gradient(135deg, #2563eb, var(--blue));
        }
        .light-mode .theme-switch {
            background: linear-gradient(135deg, #fbbf24, #f59e0b);
            border-color: #f59e0b;
            box-shadow: 0 4px 12px rgba(251, 191, 36, 0.3);
        }
        .light-mode .theme-switch:hover {
            background: linear-gradient(135deg, #f59e0b, #fbbf24);
            box-shadow: 0 6px 16px rgba(251, 191, 36, 0.4);
        }
        .stats-banner { background: linear-gradient(135deg, var(--blue), #2563eb); color: white; padding: 20px; border-radius: 12px; margin-bottom: 30px; display: flex; align-items: center; justify-content: space-between; }
        .stats-count { font-size: 2rem; font-weight: 800; }

        .cheat-sheet { background: rgba(255,255,255,0.05); padding: 15px; border-radius: 8px; margin-top: 20px; font-size: 0.9rem; border: 1px solid var(--border); }
        .light-mode .cheat-sheet { background: rgba(241, 245, 249, 0.8); }
        .cheat-sheet ul { list-style: none; padding: 0; margin: 0; }
        .cheat-sheet li { margin: 5px 0; color: var(--mute); }
        .cheat-sheet strong { color: var(--blue); display: inline-block; width: 70px; }

        @keyframes fadeIn { from { opacity: 0; transform: scale(0.95); } to { opacity: 1; transform: scale(1); } }

        /* --- MOBILE STYLES --- */
        .mobile-menu-btn {
            display: none; /* Hidden on desktop */
            position: fixed;
            top: 15px;
            left: 15px; /* <--- MOVED TO LEFT */
            z-index: 2000; /* Stays on top of the sidebar */
            background: #2c3e50;
            color: white;
            border: none;
            padding: 8px 12px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
            box-shadow: 2px 2px 5px rgba(0,0,0,0.2);
        }

        /* --- CLEAN MOBILE STYLES (Horizontal Scroll) --- */
        @media (max-width: 768px) {
            /* 1. Layout Adjustments */
            .sidebar {
                transform: translateX(-100%);
                position: fixed;
                height: 100vh;
                z-index: 1000;
                transition: transform 0.3s ease;
                box-shadow: 2px 0 10px rgba(0,0,0,0.2);
            }
            .sidebar.active { transform: translateX(0); }
            
            .main { margin-left: 0 !important; width: 100% !important; padding: 10px; }

            /* 2. MAKE TABLES SCROLLABLE (Don't break them) */
            .card {
                overflow-x: auto; /* Adds horizontal scroll if needed */
                border-radius: 8px;
            }
            
            table {
                min-width: 600px; /* Forces table to keep its shape */
            }

            /* 3. Action Buttons - Keep them inline but smaller */
            .btn {
                padding: 4px 8px !important;
                font-size: 0.75rem !important;
            }
            
            /* 4. Show the Menu Button */
            .mobile-menu-btn { display: block !important; }
        }

    </style>
</head>
<body class="<?= $_COOKIE['theme'] ?? '' ?>">
    <button class="mobile-menu-btn" onclick="toggleSidebar()">☰ Menu</button>

    <nav class="sidebar">
        <a href="?view=browse" style="text-decoration:none; color:inherit;">
            <div class="logo" style="cursor:pointer;">Rental<span style="color:var(--text)">Pro</span></div>
        </a>
        
        <?php if($user): ?>
            <div class="user-panel">
                <div style="font-size:2rem; margin-bottom:10px">👤</div>
                <strong><?= htmlspecialchars($user['first_name']) ?></strong><br>
                <span style="font-size:0.8rem; color:var(--blue); font-weight:bold"><?= strtoupper($user['role']) ?></span>
            </div>

            <?php if($app->isClient()): ?>
                <!-- Client: Showroom, My Rentals, Profile -->
                <a href="?view=browse" class="nav-link <?= $view=='browse'?'active':'' ?>">🚗 Showroom</a>
                <a href="?view=my_rentals" class="nav-link <?= $view=='my_rentals'?'active':'' ?>">📋 My Rentals</a>
                <div class="nav-link" onclick="openProfile()">⚙️ Profile</div>
            <?php elseif($app->isAgencyAdmin()): ?>
                <!-- Agency Owner: Dashboard, Manage Fleet, Manage Staff, Pending Requests, History Rent, Garage -->
                <a href="?view=agency_dashboard" class="nav-link <?= $view=='agency_dashboard'?'active':'' ?>">📊 Dashboard</a>
                <a href="?view=agency_fleet" class="nav-link <?= $view=='agency_fleet'?'active':'' ?>">🚗 Manage Fleet</a>
                <a href="?view=agency_staff" class="nav-link <?= $view=='agency_staff'?'active':'' ?>">👥 Manage Staff</a>
                <!-- PENDING REQUESTS merged into Manage Rentals -->
                <a href="?view=agency_rentals" class="nav-link <?= $view=='agency_rentals'?'active':'' ?>">📋 Manage Rentals</a>
                <a href="?view=agency_history_rent" class="nav-link <?= $view=='agency_history_rent'?'active':'' ?>">📜 History Rent</a>
                <a href="?view=reviews" class="nav-link <?= $view=='reviews'?'active':'' ?>">⭐ Reviews</a>
                <a href="?view=mechanic_portal" class="nav-link <?= $view=='mechanic_portal'?'active':'' ?>">🔧 Garage</a>
            <?php elseif($app->isAgent() && !$app->isAdmin()): ?>
                <!-- Agent: Active Rents + Request History only -->
                <a href="?view=active_rents" class="nav-link <?= $view=='active_rents'?'active':'' ?>">🏃 Active Rents</a>
                <a href="?view=rental_history" class="nav-link <?= $view=='rental_history'?'active':'' ?>">📜 Request History</a>
            <?php elseif($app->isMechanicOrAdmin() && !$app->isAgent() && !$app->isAdmin()): ?>
                <!-- Mechanic (non-admin): Garage only -->
                <a href="?view=mechanic_portal" class="nav-link <?= $view=='mechanic_portal'?'active':'' ?>">🔧 Garage</a>
            <?php elseif($app->isAdmin()): ?>
                <!-- Super Admin: Dashboard, Manage Agencies, Manage Clients, Manage Staff (no Garage) -->
                <a href="?view=dashboard" class="nav-link <?= $view=='dashboard'?'active':'' ?>">📊 Dashboard</a>
                <a href="?view=manage_agencies" class="nav-link <?= $view=='manage_agencies'?'active':'' ?>">🏢 Manage Agencies</a>
                <a href="?view=manage_clients" class="nav-link <?= $view=='manage_clients'?'active':'' ?>">👥 Manage Clients</a>
                <a href="?view=manage_staff" class="nav-link <?= $view=='manage_staff'?'active':'' ?>">👨‍💼 Manage Staff</a>
                <a href="?view=reviews" class="nav-link <?= $view=='reviews'?'active':'' ?>">⭐ Reviews</a>
            <?php endif; ?>

            <form method="POST" style="margin-top:20px"><input type="hidden" name="action" value="logout">
                <button class="btn btn-red" style="width:100%; padding:12px 20px; font-size:1rem; font-weight:600">🚪 Logout</button>
            </form>

        <?php else: ?>
            <a href="?view=browse" class="nav-link <?= $view=='browse'?'active':'' ?>">🚗 Showroom</a>
            <div style="border-top:1px solid var(--border); margin:15px 0;"></div>
            <a href="?view=login" class="nav-link <?= $view=='login'?'active':'' ?>">🔐 Login</a>
            <a href="?view=register" class="nav-link <?= $view=='register'?'active':'' ?>">📝 Register</a>
            <a href="?view=register_agency" class="nav-link <?= $view=='register_agency'?'active':'' ?>">🏢 Register Agency</a>
        <?php endif; ?>

        <div class="theme-switch" onclick="toggleTheme()">🌓 Theme</div>
    </nav>

    <main class="main">
        <?php if($app->success): ?>
            <div class="alert alert-success">✅ <?= $app->success ?></div>
        <?php endif; ?>
        <?php if($app->error): ?>
            <div class="alert alert-error">⚠️ <?= $app->error ?></div>
        <?php endif; ?>

        <?php if($view === 'client_showroom' || $view === 'browse'):
            // --- PHP LOGIC STARTS ---
            // Fetch all agencies for the filter dropdown
            $allAgencies = $app->pdo->query("SELECT id, name FROM agencies ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

            // --- PAGINATION SETUP ---
            $carsPerPage = 8;
            $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
            if ($page < 1) $page = 1;
            $offset = ($page - 1) * $carsPerPage;

            // --- BUILD QUERY ---
            $baseSql = "FROM cars c JOIN agencies a ON c.agency_id = a.id WHERE c.status='available'";
            $params = [];

            // Apply Filters (Brand, Price, Agency, Location)
            if (!empty($_GET['f_brand'])) {
                $baseSql .= " AND (c.brand LIKE ? OR c.model LIKE ?)"; 
                $searchTerm = "%" . $_GET['f_brand'] . "%";
                $params[] = $searchTerm;
                $params[] = $searchTerm;
            }
            if (!empty($_GET['f_price'])) {
                $baseSql .= " AND c.daily_price <= ?"; 
                $params[] = $_GET['f_price'];
            }
            if (!empty($_GET['f_location'])) {
                $baseSql .= " AND a.address LIKE ?";
                $params[] = "%" . $_GET['f_location'] . "%";
            }
            if (!empty($_GET['f_agency'])) {
                $baseSql .= " AND c.agency_id = ?";
                $params[] = $_GET['f_agency'];
            }

            // 1. GET TOTAL COUNT (For Pagination Buttons)
            // Use distinct grouping for accurate count
            $countSql = "SELECT COUNT(DISTINCT c.brand, c.model, c.daily_price, c.year) $baseSql";
            $stmtCount = $app->pdo->prepare($countSql);
            $stmtCount->execute($params);
            $totalCars = $stmtCount->fetchColumn();
            $totalPages = ceil($totalCars / $carsPerPage);

            // 2. GET DATA (With Pagination & Fixed car_id)
            // We use MIN(c.car_id) so the code has a valid ID to work with
            // Adapted schema: daily_price instead of price_per_day, removed image/fuel/transmission
            $sql = "SELECT MIN(c.car_id) as car_id, c.brand, c.model, c.daily_price, c.year, COUNT(*) as qty_available, 
                           a.name as ag_name, a.address as ag_address 
                    $baseSql 
                    GROUP BY c.brand, c.model, c.daily_price, c.year, a.name, a.address
                    LIMIT $carsPerPage OFFSET $offset";
        
            $stmt = $app->pdo->prepare($sql);
            $stmt->execute($params);
            $availableCars = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // --- PHP LOGIC ENDS ---
        ?> 
        
            <div class="content-header">
                <h2>🚗 Available Vehicles</h2>
            </div>
        
            <div class="card" style="margin-bottom: 20px; padding: 15px;">
                <form method="GET" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                    <input type="hidden" name="view" value="client_showroom">
                    
                    <div style="flex:1; min-width:180px;">
                        <label>Brand or Model</label>
                        <input type="text" name="f_brand" value="<?= htmlspecialchars($_GET['f_brand']??'') ?>" class="form-control" placeholder="e.g. Toyota">
                    </div>
                    
                    <div style="flex:1; min-width:180px;">
                        <label>Location</label>
                        <input type="text" name="f_location" value="<?= htmlspecialchars($_GET['f_location']??'') ?>" class="form-control" placeholder="Filter by City/Address">
                    </div>

                    <div style="flex:1; min-width:200px;">
                        <label>Filter by Agency</label>
                        <select name="f_agency" class="form-control">
                            <option value="">All Agencies</option>
                            <?php foreach($allAgencies as $agency): ?>
                                <option value="<?= $agency['id'] ?>" <?= (isset($_GET['f_agency']) && $_GET['f_agency'] == $agency['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($agency['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div style="flex:1; min-width:120px;">
                        <label>Max Price ($/day)</label>
                        <input type="number" name="f_price" value="<?= htmlspecialchars($_GET['f_price']??'') ?>" class="form-control" placeholder="100">
                    </div>
                    
                    <button type="submit" class="btn btn-blue" style="height:42px;">🔍 Filter</button>
                    <a href="?view=client_showroom" class="btn btn-secondary" style="height:42px; line-height:28px; text-align:center; display:inline-block; text-decoration:none; background:var(--mute); color:white;">Reset</a>
                </form>
            </div>
        
            <div class="grid">
                <?php foreach($availableCars as $car):
                    // Fallbacks for missing columns
                    $carImage = $car['image'] ?? null; 
                    $fuel = $car['fuel_type'] ?? 'Petrol'; 
                    $gear = $car['transmission'] ?? 'Manual';
                    $price = $car['daily_price'] ?? 0;

                    // Fetch reviews for this specific car
                    $rvQuery = $app->pdo->prepare("
                        SELECT r.rating, r.comment, u.first_name, r.created_at 
                        FROM reviews r 
                        JOIN rentals ren ON r.rental_id = ren.rental_id 
                        JOIN clients u ON ren.client_id = u.client_id 
                        WHERE ren.car_id = ?
                    ");
                    $rvQuery->execute([$car['car_id']]);
                    $carReviews = $rvQuery->fetchAll(PDO::FETCH_ASSOC);

                    // Calculate Average
                    $avgRating = 0;
                    if (count($carReviews) > 0) {
                        $sum = 0;
                        foreach ($carReviews as $r) $sum += $r['rating'];
                        $avgRating = round($sum / count($carReviews), 1);
                    }
                ?>
                <div class="card" style="position:relative; overflow:hidden">
                    <?php if($carImage): ?>
                        <img src="<?= htmlspecialchars($carImage) ?>" alt="Car" style="width:100%; height:150px; object-fit:cover; border-radius:8px;">
                    <?php else: ?>
                        <div style="width:100%; height:150px; background:#f1f5f9; display:flex; align-items:center; justify-content:center; color:#94a3b8; border-radius:8px; font-size:3rem;">
                            <?= $app->getCarEmoji($car['brand']) ?>
                        </div>
                    <?php endif; ?>
                    
                    <div style="padding:10px 0;">
                        <h3 style="margin:10px 0; font-size:1.2rem"><?= htmlspecialchars($car['brand'] . ' ' . $car['model']) ?></h3>
                        
                        <div style="margin: 10px 0; display:flex; align-items:center; gap:10px;">
                            <span style="color:#f1c40f; font-weight:bold; font-size:1.1rem;">
                                <?= $avgRating > 0 ? str_repeat('⭐', floor($avgRating)) . " ($avgRating)" : 'New (No reviews)' ?>
                            </span>
                            <?php if(count($carReviews) > 0): ?>
                                <a href="#" onclick="openCarReviews(<?= htmlspecialchars(json_encode($carReviews)) ?>); return false;" style="color:var(--blue); font-size:0.9rem; text-decoration:underline;">
                                    See <?= count($carReviews) ?> Reviews
                                </a>
                            <?php endif; ?>
                        </div>

                        <div style="font-size:1.1rem; color:var(--green); font-weight:bold; margin-bottom:10px">$<?= number_format($price, 2) ?> / day</div>
                        <p style="color:var(--mute); font-size:0.9rem; line-height:1.5;">
                            Fuel: <?= htmlspecialchars($fuel) ?> <br>
                            Gear: <?= htmlspecialchars($gear) ?> <br>
                            Year: <?= $car['year'] ?>
                        </p>
                        <p style="font-size:0.85rem; color:#666; margin-top:5px;">
                            📍 <strong><?= htmlspecialchars($car['ag_name']) ?></strong><br>
                            <?= htmlspecialchars($car['ag_address']) ?>
                        </p>
                        <div style="margin-bottom:15px;">
                            <span class="badge" style="background:var(--green)">Available: <?= $car['qty_available'] ?></span>
                        </div>

                        <?php if(!isset($_SESSION['user'])): ?>
                            <a href="?view=login" class="btn btn-secondary" style="width:100%; text-align:center; display:block; background:var(--border); color:var(--text); text-decoration:none">Login to Rent</a>
                        <?php elseif(isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'client'): ?>
                            <button onclick="openRentModel('<?= htmlspecialchars($car['brand']) ?>', '<?= htmlspecialchars($car['model']) ?>', <?= $price ?>)" class="btn btn-blue" style="width:100%">Rent Now</button>
                        <?php else: ?>
                            <button class="btn btn-secondary" disabled style="width:100%; cursor:not-allowed; opacity:0.6;">Staff Mode (View Only)</button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if ($totalPages > 1): ?>
            <div style="text-align:center; margin-top:30px; display:flex; justify-content:center; gap:10px;">
                <?php if ($page > 1): ?>
                    <a href="?view=client_showroom&page=<?= $page - 1 ?><?= isset($_GET['f_brand']) ? '&f_brand='.urlencode($_GET['f_brand']) : '' ?><?= isset($_GET['f_price']) ? '&f_price='.urlencode($_GET['f_price']) : '' ?><?= isset($_GET['f_agency']) ? '&f_agency='.urlencode($_GET['f_agency']) : '' ?><?= isset($_GET['f_location']) ? '&f_location='.urlencode($_GET['f_location']) : '' ?>" 
                       class="btn btn-secondary">⬅ Previous</a>
                <?php endif; ?>

                <span style="padding:10px 15px; background:var(--card); color:var(--text); border:1px solid var(--border); border-radius:5px; font-weight:bold;">
                    Page <?= $page ?> of <?= $totalPages ?>
                </span>

                <?php if ($page < $totalPages): ?>
                    <a href="?view=client_showroom&page=<?= $page + 1 ?><?= isset($_GET['f_brand']) ? '&f_brand='.urlencode($_GET['f_brand']) : '' ?><?= isset($_GET['f_price']) ? '&f_price='.urlencode($_GET['f_price']) : '' ?><?= isset($_GET['f_agency']) ? '&f_agency='.urlencode($_GET['f_agency']) : '' ?><?= isset($_GET['f_location']) ? '&f_location='.urlencode($_GET['f_location']) : '' ?>" 
                       class="btn btn-blue">Next ➡</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
                
            <?php if(empty($availableCars)): ?>
                <div style="text-align:center; padding:40px; color:var(--mute);">
                    <h3>😕 No cars found matching your search.</h3>
                    <p>Try adjusting your filters or check back later.</p>
                </div>
            <?php endif; ?>

            <!-- Book Modal (Ensuring it exists for the book function) -->
            <div id="bookModal" class="modal"><div class="modal-box"><span onclick="closeModals()" class="close">&times;</span><h3>Book Car</h3>
            <form method="POST">
                <input type="hidden" name="action" value="book_car">
                <input type="hidden" name="car_id" id="book_car_id">
                <input type="hidden" name="brand" id="book_brand">
                <input type="hidden" name="model" id="book_model">
                <input type="hidden" id="book_daily_price">
            <label>Start Date</label><input type="date" name="start_date" id="start_date" required min="<?= date('Y-m-d') ?>">
            <label>Return Date</label><input type="date" name="end_date" id="end_date" required>
            <div id="total_price_display" style="padding:15px; background:rgba(16,185,129,0.1); border:1px solid var(--green); border-radius:8px; margin:15px 0; display:none;">
                <strong style="color:var(--green); font-size:1.2rem;">Total: $<span id="total_amount">0.00</span></strong>
            </div>
            <button class="btn btn-green" style="width:100%">Submit Request</button></form></div></div>

            <div id="modalShowReviews" class="modal">
                <div class="modal-box" style="max-width:600px;">
                    <span onclick="document.getElementById('modalShowReviews').classList.remove('active')" class="close">&times;</span>
                    <h3>📢 Client Reviews</h3>
                    <div id="reviewsList" style="max-height:400px; overflow-y:auto; margin-top:15px;">
                        </div>
                    <div style="text-align:right; margin-top:20px;">
                        <button class="btn btn-secondary" onclick="document.getElementById('modalShowReviews').classList.remove('active')">Close</button>
                    </div>
                </div>
            </div>

            <script>
            function openCarReviews(reviews) {
                const container = document.getElementById('reviewsList');
                container.innerHTML = ''; // Clear old

                if (reviews.length === 0) return;

                reviews.forEach(r => {
                    const div = document.createElement('div');
                    div.style.borderBottom = '1px solid #eee';
                    div.style.padding = '10px 0';
                    div.innerHTML = `
                        <div style="display:flex; justify-content:space-between;">
                            <strong>${r.first_name}</strong>
                            <span style="color:#f1c40f;">${'⭐'.repeat(r.rating)}</span>
                        </div>
                        <p style="margin:5px 0; color:var(--text);">${r.comment}</p>
                        <small style="color:var(--mute);">${r.created_at}</small>
                    `;
                    container.appendChild(div);
                });

                document.getElementById('modalShowReviews').classList.add('active');
            }
            </script>

        <?php elseif($view === 'login'): ?>
            <div class="card" style="max-width:400px; margin:50px auto;">
                <h2 style="text-align:center">Welcome Back</h2>
                <p style="text-align:center; font-size:0.9em; color:var(--mute); margin-top:0; margin-bottom:15px;">
                </p>

                <form method="POST"><input type="hidden" name="action" value="login">
                <label>Email</label><input type="email" name="email" id="login_email" required>
                <label>Password</label><input type="password" name="password" id="login_password" required>
                <button class="btn" style="width:100%; margin-top:10px">Sign In</button></form>
                
                <div style="margin-top: 20px; padding-top: 15px; border-top: 1px solid rgba(0,0,0,0.1); text-align: center;">
                    <p style="margin-bottom: 10px; font-size: 0.8rem; opacity: 0.7;">🚀 Quick Access (Click to Fill) Password : pass123</p>
                    
                    <div style="display: flex; justify-content: center; gap: 8px; flex-wrap: wrap;">
                        <button type="button" onclick="fillLogin('admin@agency.com', 'pass123')" 
                                class="btn" style="background: #333; color: white; font-size: 0.75rem; padding: 5px 10px;">
                            Admin
                        </button>

                        <button type="button" onclick="fillLogin('owner@mainagency.com', 'pass123')" 
                                class="btn" style="background: #007bff; color: white; font-size: 0.75rem; padding: 5px 10px;">
                            Owner
                        </button>

                        <button type="button" onclick="fillLogin('agent@agency.com', 'pass123')" 
                                class="btn" style="background: #28a745; color: white; font-size: 0.75rem; padding: 5px 10px;">
                            Agent
                        </button>

                        <button type="button" onclick="fillLogin('mech@agency.com', 'pass123')" 
                                class="btn" style="background: #ffc107; color: black; font-size: 0.75rem; padding: 5px 10px;">
                            Mech
                        </button>
                        
                        <button type="button" onclick="fillLogin('alice@test.com', 'pass123')" 
                                class="btn" style="background: #6c757d; color: white; font-size: 0.75rem; padding: 5px 10px;">
                            Client
                        </button>
                    </div>
                </div>
                <p style="text-align:center; font-size:0.9em; margin-top:20px">Don't have an account? <a href="?view=register" style="color:var(--blue); font-weight:bold">Register here</a></p>
            </div>

        <?php elseif($view === 'register'): ?>
            <div class="card" style="max-width:500px; margin:20px auto;">
                <h2 style="text-align:center">Create Account</h2>
                <form method="POST"><input type="hidden" name="action" value="register">
                <div style="display:flex; gap:15px">
                    <div style="flex:1"><label>First Name</label><input type="text" name="fname" required></div>
                    <div style="flex:1"><label>Last Name</label><input type="text" name="lname" required></div>
                </div>
                <label>Email</label><input type="email" name="email" required>
                <label>Phone</label><input type="tel" name="phone" required pattern="[0-9]+" title="Phone number must contain only numbers">
                <label>Driver License</label><input type="text" name="license" required>
                <label>Password</label><input type="password" name="password" required>
                <button class="btn" style="width:100%; margin-top:10px">Create Account</button></form>
            </div>

        <?php elseif($view === 'register_agency'): ?>
            <div class="card" style="max-width:600px; margin:20px auto;">
                <h2 style="text-align:center">🏢 Register Your Agency</h2>
                <form method="POST"><input type="hidden" name="action" value="register_agency">
                
                <h3 style="color:var(--blue); margin-top:25px; margin-bottom:15px">Agency Information</h3>
                <label>Agency Name</label><input type="text" name="name" required>
                <label>Agency Address</label><input type="text" name="address" required>
                <label>Agency Phone</label><input type="tel" name="phone" required pattern="[0-9]+" title="Phone number must contain only numbers">
                
                <h3 style="color:var(--blue); margin-top:25px; margin-bottom:15px">Agency Administrator</h3>
                <div style="display:flex; gap:15px">
                    <div style="flex:1"><label>First Name</label><input type="text" name="admin_fname" required></div>
                    <div style="flex:1"><label>Last Name</label><input type="text" name="admin_lname" required></div>
                </div>
                <label>Admin Email</label><input type="email" name="admin_email" required>
                <label>Admin Phone</label><input type="tel" name="admin_phone" required pattern="[0-9]+" title="Phone number must contain only numbers">
                <label>Admin Password</label><input type="password" name="admin_password" required>
                
                <button class="btn btn-green" style="width:100%; margin-top:20px">Register Agency</button>
                </form>
                
                <p style="text-align:center; font-size:0.85rem; color:var(--mute); margin-top:20px;">After registration, wait for admin approval before you can log in.</p>
            </div>

        <?php elseif($view === 'dashboard' && $app->isAdmin()): 
            $totalActiveAgencies = count($app->getActiveAgencies());
            $totalPendingAgencies = count($app->getPendingAgencies());
            $totalContractEarnings = $app->getTotalContractEarnings();
        ?>
            <div class="stats-banner">
                <div>
                    <div style="font-size:0.9rem; text-transform:uppercase; margin-bottom:5px">Platform Agencies</div>
                    <div class="stats-desc">Active: <?= $totalActiveAgencies ?> | Pending: <?= $totalPendingAgencies ?></div>
                </div>
                <div class="stats-count"><?= $totalActiveAgencies + $totalPendingAgencies ?> <span style="font-size:1rem; font-weight:400">Total</span></div>
            </div>

            <div class="card" style="background: linear-gradient(135deg, var(--blue), #1e40af); color: white; margin-bottom: 30px;">
                <h3 style="color: white; margin-top: 0;">💰 Total Contract Earnings</h3>
                <div style="font-size: 2.5rem; font-weight: 800;">$<?= number_format($totalContractEarnings, 2) ?></div>
                <div style="font-size: 0.9rem; opacity: 0.9; margin-top: 5px;">Sum of all active agency contract costs</div>
            </div>

            <div class="card">
                <h3>🏢 Pending Agency Registrations</h3>
                <?php $pendingAgencies = $app->getPendingAgencies(); 
                if(empty($pendingAgencies)): ?>
                    <p style="color:var(--mute)">No pending agency registrations.</p>
                <?php else: ?>
                <table><tr><th>Name</th><th>Address</th><th>Phone</th><th>Actions</th></tr>
                <?php foreach($pendingAgencies as $ag): ?>
                <tr>
                    <td><b><?= htmlspecialchars($ag['name']) ?></b></td>
                    <td><?= htmlspecialchars($ag['address']) ?></td>
                    <td><?= htmlspecialchars($ag['phone']) ?></td>
                    <td>
                        <button onclick="openApproveAgency(<?= $ag['id'] ?>)" class="btn btn-green" style="padding:5px 10px; font-size:0.8rem">✓ Approve</button>
                        <form method="POST" style="display:inline"><input type="hidden" name="action" value="agency_decision"><input type="hidden" name="agency_id" value="<?= $ag['id'] ?>"><input type="hidden" name="decision" value="rejected"><input type="hidden" name="contract_cost" value="0"><button class="btn btn-red" style="padding:5px 10px; font-size:0.8rem">✗ Reject</button></form>
                    </td>
                </tr>
                <?php endforeach; ?></table>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3>✅ Active Agencies</h3>
                <?php $activeAgencies = $app->getActiveAgencies(); 
                if(empty($activeAgencies)): ?>
                    <p style="color:var(--mute)">No active agencies yet.</p>
                <?php else: ?>
                <table><tr><th>Name</th><th>Phone</th><th>Contract Cost</th><th>Admin</th></tr>
                <?php foreach($activeAgencies as $ag): 
                    $adminStaff = $app->getAgencyStaff($ag['id']);
                    $adminName = '';
                    foreach($adminStaff as $st) {
                        if($st['role'] === 'agency_admin') {
                            $adminName = htmlspecialchars($st['first_name'] . ' ' . $st['last_name']);
                            break;
                        }
                    }
                ?>
                <tr>
                    <td><b><?= htmlspecialchars($ag['name']) ?></b></td>
                    <td><?= htmlspecialchars($ag['phone']) ?></td>
                    <td><strong style="color:var(--blue)">$<?= number_format($ag['contract_cost'], 2) ?></strong></td>
                    <td><?= $adminName ?: '<span style="color:var(--mute)">-</span>' ?></td>
                </tr>
                <?php endforeach; ?></table>
                <?php endif; ?>
            </div>

            <div class="grid" style="margin-bottom:30px;">
                <button onclick="window.location='?view=manage_agencies'" class="btn btn-blue">🏢 Go to Manage Agencies</button>
            </div>

        <?php elseif($view === 'agent_portal' && $app->isAgentOrAdmin()): ?>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px">
                <h2>Agent Workspace</h2>
            </div>

            <div class="card">
                <h3>⏳ Pending Requests</h3>
                <?php $pend = $app->getPendingRentals(); if(!$pend) echo "<p style='color:var(--mute)'>No pending requests.</p>"; else { ?>
                <table><tr><th>Client</th><th>Car</th><th>Dates</th><th>Total Cost</th><th>Action</th></tr>
                <?php foreach($pend as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['first_name']) ?><br><small><?= $r['phone'] ?></small></td>
                    <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                    <td><?= $r['start_date'] ?> / <?= $r['end_date'] ?></td>
                    <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                    <td>
                        <form method="POST" style="display:inline"><input type="hidden" name="action" value="agent_decision"><input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>"><input type="hidden" name="car_id" value="<?= $r['car_id'] ?>"><button name="decision" value="approve" class="btn btn-green">Accept</button></form>
                        <form method="POST" style="display:inline"><input type="hidden" name="action" value="agent_decision"><input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>"><input type="hidden" name="car_id" value="<?= $r['car_id'] ?>"><button name="decision" value="reject" class="btn btn-red">Reject</button></form>
                    </td>
                </tr>
                <?php endforeach; ?></table>
                <?php } ?>
            </div>

            <div class="card">
                <h3>🚙 Active Rentals</h3>
                <table><tr><th>Client</th><th>Car</th><th>Total Cost</th><th>Action</th></tr>
                <?php foreach($app->getActiveRentals() as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['first_name']) ?></td>
                    <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                    <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                    <td><form method="POST"><input type="hidden" name="action" value="return_car"><input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>"><input type="hidden" name="car_id" value="<?= $r['car_id'] ?>"><button class="btn btn-blue">Process Return</button></form></td>
                </tr>
                <?php endforeach; ?></table>
            </div>

        <?php elseif($view === 'mechanic_portal' && $app->isMechanicOrAdmin()): ?>
            <h2>🔧 Garage</h2>

            <?php
                $mechanicId = $_SESSION['user']['staff_id'] ?? null;
                $mechanic = $mechanicId ? $app->getStaffById($mechanicId) : null;
                $mechanicAgency = $mechanic['agency_id'] ?? null;
                // Filter queue by agency unless global admin
                $queue = $app->getCarQueue();
                if (!$app->isAdmin() && $mechanicAgency) {
                    $queue = array_filter($queue, function($q) use($mechanicAgency){ return intval($q['agency_id']) === intval($mechanicAgency); });
                }

                // Cars list: agency-specific for mechanics, full list for admins
                if (!$app->isAdmin() && $mechanicAgency) {
                    $cars = $app->getAgencyCars($mechanicAgency);
                } else {
                    $cars = $app->getAllCars();
                }
            ?>

            <div class="card">
                <h3>📋 Car Queue</h3>
                <?php if(empty($queue)): ?>
                    <p style="color:var(--mute)">No cars in queue for your agency.</p>
                <?php else: ?>
                <table><tr><th>#</th><th>Car</th><th>Added</th><th>Status</th><th>Notes</th><th>Action</th></tr>
                <?php foreach(array_values($queue) as $idx => $q): ?>
                <tr>
                    <td><strong>#<?= $idx + 1 ?></strong></td>
                    <td>
                        <div style="display:flex; align-items:center; gap:10px">
                            <span style="font-size:1.5rem"><?= $app->getCarEmoji($q['brand']) ?></span>
                            <div>
                                <strong><?= htmlspecialchars($q['brand'].' '.$q['model']) ?></strong><br>
                                <small style="color:var(--mute)"><?= htmlspecialchars($q['license_plate']) ?></small>
                            </div>
                        </div>
                    </td>
                    <td><?= date('M d, Y', strtotime($q['added_at'])) ?></td>
                    <td><span class="badge <?= $q['queue_status'] === 'in_progress' ? 'b-rented' : 'b-pending' ?>"><?= strtoupper(str_replace('_', ' ', $q['queue_status'])) ?></span></td>
                    <td><?= htmlspecialchars($q['notes'] ?: '-') ?></td>
                    <td>
                        <?php if($q['queue_status'] === 'waiting'): ?>
                            <form method="POST" style="display:inline"><input type="hidden" name="action" value="mechanic_update"><input type="hidden" name="type" value="start_repair"><input type="hidden" name="maintenance_id" value="<?= $q['maintenance_id'] ?>"><button class="btn">🔧 Start Repair</button></form>
                        <?php endif; ?>
                        <button onclick="finishRepair(<?= $q['car_id'] ?>, <?= $q['maintenance_id'] ?>)" class="btn btn-green">✅ Complete</button>
                    </td>
                </tr>
                <?php endforeach; ?></table>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3>🚗 Fleet (Your Agency)</h3>
                <table><tr><th>Car</th><th>Status</th><th>Action</th></tr>
                <?php foreach($cars as $c): ?>
                <tr>
                    <td><?= htmlspecialchars($c['brand'].' '.$c['model']) ?></td>
                    <td><span class="badge b-<?= $c['status'] ?>"><?= strtoupper($c['status']) ?></span></td>
                    <td>
                        <?php if($c['status'] === 'maintenance'): ?>
                            <span style="color:var(--mute)">In Maintenance</span>
                        <?php elseif($c['status'] === 'rented'): ?>
                            <span style="color:var(--red)">Cannot send to maintenance - Car is rented</span>
                        <?php else: ?>
                            <button onclick="addToQueue(<?= $c['car_id'] ?>)" class="btn btn-red">⚠️ Send to Maintenance</button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?></table>
            </div>
            
            <div id="modalRepair" class="modal"><div class="modal-box"><span onclick="closeModals()" class="close">&times;</span><h3>Report Repair</h3>
            <form method="POST"><input type="hidden" name="action" value="mechanic_update"><input type="hidden" name="type" value="finish_maintenance"><input type="hidden" name="car_id" id="rep_car_id">
            <label>Work Description</label><textarea name="description" required></textarea>
            <label>Cost ($)</label><input type="number" name="cost" required step="0.01">
            <button class="btn btn-green" style="width:100%">Submit Log</button></form></div></div>
            
            <div id="modalAddQueue" class="modal"><div class="modal-box"><span onclick="closeModals()" class="close">&times;</span><h3>Add to Queue</h3>
            <form method="POST" id="queueForm"><input type="hidden" name="action" value="mechanic_update"><input type="hidden" name="type" value="send_to_maintenance"><input type="hidden" name="car_id" id="queue_car_id">
            <label>Notes (Optional)</label><textarea name="notes" id="queue_notes" placeholder="What needs to be fixed?"></textarea>
            <button class="btn btn-red" style="width:100%">Add to Queue</button></form></div></div>

        <?php elseif($view === 'my_rentals' && $app->isClient()): ?>
            <h2>My History</h2>
            <div class="card">
                <table><tr><th>Car</th><th>Dates</th><th>Total Price</th><th>Status</th><th>Action</th></tr>
                <?php foreach($app->getMyRentals($user['client_id']) as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                    <td><?= $r['start_date'] ?> / <?= $r['end_date'] ?></td>
                    <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                    <td><span class="badge b-<?= $r['status'] ?>"><?= strtoupper($r['status']) ?></span></td>
                    <td>
                        <?php if($r['status'] === 'pending'): ?>
                            <form method="POST" style="display:inline" onsubmit="return confirm('Are you sure you want to cancel this rental request?');">
                                <input type="hidden" name="action" value="cancel_rental">
                                <input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>">
                                <button class="btn btn-red" style="padding:5px 10px; font-size:0.8rem">Cancel</button>
                            </form>
                        <?php elseif($r['status'] === 'completed' && empty($r['review_id'])): ?>
                            <button onclick="openReviewModal(<?= $r['rental_id'] ?>)" class="btn btn-warning" style="padding:5px 10px; font-size:0.8rem; background:#f59e0b; color:black;">⭐ Rate</button>
                        <?php elseif($r['status'] === 'completed' && !empty($r['review_id'])): ?>
                             <span style="color:var(--green); font-weight:bold;">✓ Reviewed</span>
                        <?php else: ?>
                            <span style="color:var(--mute); font-size:0.85rem">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?></table>
            </div>

            <!-- Client Review Modal -->
            <div id="modalReview" class="modal">
                <div class="modal-box">
                    <span onclick="closeModals()" class="close">&times;</span>
                    <h3>⭐⭐⭐⭐⭐ Rate Your Experience</h3>
                    <form method="POST">
                        <input type="hidden" name="action" value="submit_review">
                        <input type="hidden" name="rental_id" id="review_rental_id">
                        <div style="margin-bottom:15px;">
                            <label style="font-weight:bold;">Stars (0-5)</label>
                            <select name="rating" class="form-control" required style="font-size:1.2rem; margin-top:5px;">
                                <option value="5">⭐⭐⭐⭐⭐ (5) - Excellent</option>
                                <option value="4">⭐⭐⭐⭐ (4) - Good</option>
                                <option value="3">⭐⭐⭐ (3) - Average</option>
                                <option value="2">⭐⭐ (2) - Poor</option>
                                <option value="1">⭐ (1) - Terrible</option>
                                <option value="0">💩 (0) - Worst</option>
                            </select>
                        </div>
                        <div style="margin-bottom:15px;">
                            <label style="font-weight:bold;">Feedback / Report</label>
                            <textarea name="comment" class="form-control" rows="4" placeholder="Describe your experience or report an issue..." style="margin-top:5px;"></textarea>
                        </div>
                        <button type="submit" class="btn btn-blue" style="width:100%">Submit Review</button>
                    </form>
                </div>
            </div>

            <script>
            function openReviewModal(id) { 
                document.getElementById('review_rental_id').value = id; 
                document.getElementById('modalReview').classList.add('active'); 
            }
            </script>

        <?php elseif($view === 'manage_agencies' && $app->isAdmin() && !isset($_GET['agency_staff'])): ?>
            <h2>🏢 Manage Agencies</h2>
            <button class="btn btn-green" onclick="openAddAgency()" style="margin-bottom:15px;">+ Add New Agency</button>
            <div class="card">
                <table><tr><th>Name</th><th>Address</th><th>Phone</th><th>Status</th><th>Contract Cost</th><th>Admin Name</th><th>Actions</th></tr>
                <?php foreach($app->getAgencies() as $ag): 
                    $adminStaff = $app->getAgencyStaff($ag['id']);
                    $adminName = '';
                    foreach($adminStaff as $st) {
                        if($st['role'] === 'agency_admin') {
                            $adminName = htmlspecialchars($st['first_name'] . ' ' . $st['last_name']);
                            break;
                        }
                    }
                ?>
                <tr>
                    <td><?= htmlspecialchars($ag['name']) ?></td>
                    <td><?= htmlspecialchars($ag['address'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($ag['phone']) ?></td>
                    <td><span class="badge b-<?= $ag['status'] ?>"><?= strtoupper($ag['status']) ?></span></td>
                    <td><strong style="color:var(--green)">$<?= number_format($ag['contract_cost'] ?? 0, 2) ?></strong></td>
                    <td><?= $adminName ?: '-' ?></td>
                    <td>
                        <button class="btn btn-sm" onclick='editAgency(<?= json_encode($ag) ?>)' style="margin-right:5px">✏️ Edit</button>
                        <button class="btn btn-sm" onclick='manageAgencyStaff(<?= json_encode($ag) ?>)' style="margin-right:5px">👥 Staff</button>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this agency and all related data?');">
                            <input type="hidden" name="action" value="delete_agency">
                            <input type="hidden" name="agency_id" value="<?= $ag['id'] ?>">
                            <button class="btn btn-sm btn-red">🗑️ Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?></table>
            </div>
        
        <?php elseif($view === 'manage_agencies' && $app->isAdmin() && isset($_GET['agency_staff'])): 
            $agencyId = intval($_GET['agency_staff']);
            $agency = $app->getAgencyById($agencyId);
            $staff = $app->getAgencyStaff($agencyId);
        ?>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px">
                <h2>👥 Staff: <?= htmlspecialchars($agency['name']) ?></h2>
                <button onclick="window.location='?view=manage_agencies'" class="btn">← Back to Agencies</button>
            </div>
            
            <button class="btn btn-green" onclick="openAddUserModal(<?= $agencyId ?>)" style="margin-bottom:15px;">+ Add Staff Member</button>
            
            <div class="card">
                <?php if(empty($staff)): ?>
                    <p style="color:var(--mute)">No staff members found for this agency.</p>
                <?php else: ?>
                <table><tr><th>Name</th><th>Role</th><th>Email</th><th>Phone</th><th>Actions</th></tr>
                <?php foreach($staff as $s): ?>
                <tr>
                    <td><b><?= htmlspecialchars($s['first_name'].' '.$s['last_name']) ?></b></td>
                    <td><span class="badge" style="background:var(--border); color:var(--text)"><?= strtoupper($s['role']) ?></span></td>
                    <td><?= htmlspecialchars($s['email']) ?></td>
                    <td><?= htmlspecialchars($s['phone']) ?></td>
                    <td>
                        <button class="btn btn-sm" onclick="editUser(<?= htmlspecialchars(json_encode(array_merge($s, ['user_type' => 'staff', 'user_id' => $s['staff_id'], 'role' => $s['role']]))) ?>)" style="margin-right:5px">✏️ Edit</button>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this staff member?');">
                            <input type="hidden" name="action" value="delete_user">
                            <input type="hidden" name="user_id" value="<?= $s['staff_id'] ?>">
                            <input type="hidden" name="user_type" value="staff">
                            <button class="btn btn-sm btn-red">🗑️ Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
                <?php endif; ?>
            </div>

        <?php elseif($view === 'manage_clients' && $app->isAdmin()): ?>
            <h2>👥 Manage Clients</h2>
            <button class="btn btn-green" onclick="openAddClient()" style="margin-bottom:15px;">+ Add New Client</button>
            <div class="card">
                <table><tr><th>Name</th><th>Email</th><th>Phone</th><th>License</th><th>Actions</th></tr>
                <?php foreach($app->getClients() as $cl): ?>
                <tr>
                    <td><?= htmlspecialchars($cl['first_name'].' '.$cl['last_name']) ?></td>
                    <td><?= htmlspecialchars($cl['email']) ?></td>
                    <td><?= htmlspecialchars($cl['phone']) ?></td>
                    <td><?= htmlspecialchars($cl['driver_license'] ?? '-') ?></td>
                    <td>
                        <button class="btn btn-sm" onclick='editClient(<?= json_encode($cl) ?>)'>✏️ Edit</button>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this client?');">
                            <input type="hidden" name="action" value="delete_client">
                            <input type="hidden" name="user_id" value="<?= $cl['user_id'] ?>">
                            <button class="btn btn-sm btn-red" type="submit">🗑️ Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>
        <?php elseif($view === 'manage_staff' && $app->isAdmin()): ?>
            <h2>👨‍💼 Manage Staff</h2>
            <button class="btn btn-green" onclick="openAddStaff()" style="margin-bottom:15px;">+ Add New Staff</button>
            <div class="card">
                <table><tr><th>Name</th><th>Role</th><th>Email</th><th>Phone</th><th>Agency</th><th>Actions</th></tr>
                <?php foreach($app->getStaff() as $s): 
                    $agencyName = '';
                    if (!empty($s['agency_id'])) {
                        $ag = $app->getAgencyById($s['agency_id']);
                        $agencyName = $ag ? htmlspecialchars($ag['name']) : 'Unknown Agency';
                    } else {
                        $agencyName = '<span style="color:var(--mute)">Global Admin</span>';
                    }
                ?>
                <tr>
                    <td><b><?= htmlspecialchars($s['first_name'].' '.$s['last_name']) ?></b></td>
                    <td><span class="badge" style="background:var(--border); color:var(--text)"><?= strtoupper($s['role']) ?></span></td>
                    <td><?= htmlspecialchars($s['email']) ?></td>
                    <td><?= htmlspecialchars($s['phone'] ?? '-') ?></td>
                    <td><?= $agencyName ?></td>
                    <td>
                        <button class="btn btn-sm" onclick="editUser(<?= htmlspecialchars(json_encode(array_merge($s, ['user_type' => 'staff', 'user_id' => $s['staff_id'], 'role' => $s['role']]))) ?>)" style="margin-right:5px">✏️ Edit</button>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this staff member?');">
                            <input type="hidden" name="action" value="delete_user">
                            <input type="hidden" name="user_id" value="<?= $s['staff_id'] ?>">
                            <input type="hidden" name="user_type" value="staff">
                            <button class="btn btn-sm btn-red">🗑️ Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>
        <?php elseif($view === 'agency_dashboard' && $app->isAgencyAdmin()): 
            $agencyId = $_SESSION['user']['agency_id'];
            $agencyCars = $app->getAgencyCars($agencyId);
            $agencyStaff = $app->getAgencyStaff($agencyId);
            $agencyRentals = $app->getAgencyRentals($agencyId);
            // Earnings: Sum of completed rentals for this agency
            $completedRentals = $app->pdo->query("SELECT SUM(total_price) as total FROM rentals r JOIN cars c ON r.car_id=c.car_id WHERE c.agency_id=" . intval($agencyId) . " AND r.status='completed'")->fetch(PDO::FETCH_ASSOC);
            $totalEarnings = $completedRentals['total'] ? floatval($completedRentals['total']) : 0;
            // Cars currently in maintenance
            $maintenanceCars = $app->pdo->query("SELECT c.*, COUNT(m.maintenance_id) as maintenance_count FROM cars c LEFT JOIN maintenance m ON c.car_id=m.car_id WHERE c.agency_id=" . intval($agencyId) . " AND c.status='maintenance' GROUP BY c.car_id")->fetchAll(PDO::FETCH_ASSOC);
            // Maintenance activity (current + recently finished)
            $maintenanceLogs = $app->getAgencyMaintenanceLogs($agencyId);
            // FETCH MECHANIC REPORT DATA
            // 1. Current Active Repairs (Cars currently in the shop)
            $currentRepairs = $app->pdo->query("
                SELECT m.*, c.brand, c.model, c.license_plate, 
                       CONCAT(s.first_name, ' ', s.last_name) as mechanic_name
                FROM maintenance m 
                JOIN cars c ON m.car_id = c.car_id 
                LEFT JOIN staff s ON m.staff_id = s.staff_id
                WHERE c.agency_id = " . intval($agencyId) . " 
                AND m.status != 'completed'
                ORDER BY m.maintenance_date DESC
            ")->fetchAll(PDO::FETCH_ASSOC);

            // 2. Repair History (Last 10 completed jobs)
            $repairHistory = $app->pdo->query("
                SELECT m.*, c.brand, c.model, c.license_plate
                FROM maintenance m 
                JOIN cars c ON m.car_id = c.car_id 
                WHERE c.agency_id = " . intval($agencyId) . " 
                AND m.status = 'completed'
                ORDER BY m.maintenance_date DESC 
                LIMIT 10
            ")->fetchAll(PDO::FETCH_ASSOC);
        ?>
            <h2>📊 Agency Dashboard</h2>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-bottom: 20px;">
                <div class="stats-banner">
                    <div>
                        <div style="font-size:0.9rem; text-transform:uppercase; margin-bottom:5px">Fleet Size</div>
                        <div class="stats-desc"><?= count($agencyCars) ?> vehicles</div>
                    </div>
                    <div class="stats-count"><?= count($agencyCars) ?></div>
                </div>
    
                <div class="stats-banner" style="background:var(--green);">
                    <div>
                        <div style="font-size:0.9rem; text-transform:uppercase; margin-bottom:5px">Total Earnings</div>
                        <div style="font-size:0.75rem; color:rgba(255,255,255,0.9)">From completed rentals</div>
                    </div>
                    <div class="stats-count">$<?= number_format($totalEarnings, 2) ?></div>
                </div>
    
                <div class="stats-banner" style="background:var(--blue);">
                    <div>
                        <div style="font-size:0.9rem; text-transform:uppercase; margin-bottom:5px">Staff Members</div>
                        <div class="stats-desc"><?= count($agencyStaff) ?> team members</div>
                    </div>
                    <div class="stats-count"><?= count($agencyStaff) ?></div>
                </div>
    
                <?php $activeCount = count($app->getActiveRentals($agencyId)); ?>
                <div class="stats-banner" style="background:var(--green);">
                    <div>
                        <div style="font-size:0.9rem; text-transform:uppercase; margin-bottom:5px">Active Rentals</div>
                        <div class="stats-desc">Ongoing rentals</div>
                    </div>
                    <div class="stats-count"><?= $activeCount ?></div>
                </div>
                
                <!-- Pending Requests Card -->
                <div class="card" style="height: 100%;">
                    <h3>⏳ Pending Requests</h3>
                    <?php 
                    // Fetch latest 3 pending requests for the dashboard widget
                    $dashboardPending = $app->pdo->query("
                        SELECT r.*, c.brand, c.model, client.first_name, client.last_name 
                        FROM rentals r 
                        JOIN cars c ON r.car_id = c.car_id 
                        JOIN clients client ON r.client_id = client.client_id 
                        WHERE c.agency_id = " . intval($agencyId) . " AND r.status = 'pending' 
                        ORDER BY r.rental_id DESC 
                        LIMIT 3
                    ")->fetchAll(PDO::FETCH_ASSOC);
                    
                    if(empty($dashboardPending)): ?>
                        <p style="color:var(--mute)">No pending requests.</p>
                    <?php else: ?>
                        <table style="font-size:0.9rem;">
                            <?php foreach($dashboardPending as $pm): ?>
                            <tr>
                                <td><?= htmlspecialchars($pm['brand']) ?></td>
                                <td><?= htmlspecialchars($pm['first_name']) ?></td>
                                <td>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="action" value="agent_decision">
                                        <input type="hidden" name="rental_id" value="<?= $pm['rental_id'] ?>">
                                        <input type="hidden" name="car_id" value="<?= $pm['car_id'] ?>">
                                        <button name="decision" value="approve" class="btn btn-sm btn-green">✓</button>
                                        <button name="decision" value="reject" class="btn btn-sm btn-red">✗</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <?php if(!empty($maintenanceCars)): ?>
            <div class="card" style="margin-top:20px;">
                <h3>🔧 Maintenance Status</h3>
                <table><tr><th>Car</th><th>Status</th><th>Maintenance Items</th></tr>
                <?php foreach($maintenanceCars as $car): ?>
                <tr>
                    <td><b><?= htmlspecialchars($car['brand'].' '.$car['model']) ?></b></td>
                    <td><span class="badge" style="background:var(--red); color:white;">MAINTENANCE</span></td>
                    <td><?= intval($car['maintenance_count']) ?> item(s)</td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>
            <?php endif; ?>

            <?php if(!empty($maintenanceLogs)): ?>
            <div class="card">
                <h3>🔧 Recent Maintenance Activity</h3>
                <table><tr><th>Date</th><th>Car</th><th>Status</th><th>Description</th><th>Cost</th><th>Mechanic</th></tr>
                <?php foreach($maintenanceLogs as $log): ?>
                <tr>
                    <td><?= htmlspecialchars($log['maintenance_date']) ?></td>
                    <td><b><?= htmlspecialchars($log['brand'].' '.$log['model']) ?></b><br><small style="color:var(--mute)"><?= htmlspecialchars($log['license_plate']) ?></small></td>
                    <td><span class="badge b-<?= $log['car_status'] === 'maintenance' ? 'maintenance' : 'available' ?>"><?= strtoupper($log['car_status']) ?></span></td>
                    <td><?= htmlspecialchars($log['description']) ?></td>
                    <td><strong style="color:var(--green)">$<?= number_format((float)$log['cost'], 2) ?></strong></td>
                    <td><?= htmlspecialchars($log['performed_by'] ?: '-') ?></td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>
            <?php endif; ?>
        <?php elseif($view === 'agency_fleet' && $app->isAgencyAdmin()): 
            $agencyId = $_SESSION['user']['agency_id'];
            $agencyCars = $app->getAgencyCars($agencyId);
        ?>
            <h2>🚗 Fleet Management</h2>
            <button onclick="resetCarForm(); document.getElementById('modalCar').classList.add('active')" class="btn btn-green" style="margin-bottom:15px;">➕ Add Car</button>
            <div class="card">
                <table><tr><th>Brand</th><th>Model</th><th>Plate</th><th>Price/Day</th><th>Mileage</th><th>Status</th><th>Actions</th></tr>
                <?php foreach($agencyCars as $c): ?>
                <tr>
                    <td><b><?= htmlspecialchars($c['brand']) ?></b></td>
                    <td><?= htmlspecialchars($c['model']) ?></td>
                    <td><code><?= htmlspecialchars($c['license_plate']) ?></code></td>
                    <td><strong style="color:var(--blue)">$<?= $c['daily_price'] ?></strong></td>
                    <td><?= intval($c['mileage']) ?> km</td>
                    <td><span class="badge" style="background:var(--<?= $c['status'] === 'available' ? 'green' : ($c['status'] === 'rented' ? 'blue' : 'red') ?>); color:white;"><?= strtoupper($c['status']) ?></span></td>
                    <td>
                        <button class="btn btn-sm" onclick='editCar(<?= json_encode($c) ?>)' style="margin-right:5px">✏️ Edit</button>
                        <?php if($c['status'] === 'maintenance'): ?>
                            <span style="color:var(--mute); margin-right:5px;">In Maintenance</span>
                        <?php elseif($c['status'] === 'rented'): ?>
                        <?php else: ?>
                        <?php endif; ?>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this car?');">
                            <input type="hidden" name="action" value="delete_car">
                            <input type="hidden" name="car_id" value="<?= $c['car_id'] ?>">
                            <button class="btn btn-sm btn-red">🗑️ Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>

        <?php elseif($view === 'agency_staff' && $app->isAgencyAdmin()): 
            $agencyId = $_SESSION['user']['agency_id'];
            $agencyStaff = $app->getAgencyStaff($agencyId);
        ?>
            <h2>👥 Staff Management</h2>
            <button onclick="openAddUser()" class="btn btn-green" style="margin-bottom:15px;">➕ Add Staff</button>
            <div class="card">
                <table><tr><th>Name</th><th>Role</th><th>Email</th><th>Phone</th><th>Actions</th></tr>
                <?php foreach($agencyStaff as $s): ?>
                <tr>
                    <td><b><?= htmlspecialchars($s['first_name'].' '.$s['last_name']) ?></b></td>
                    <td><span class="badge" style="background:var(--border); color:var(--text)"><?= strtoupper($s['role']) ?></span></td>
                    <td><?= $s['email'] ?></td>
                    <td><?= $s['phone'] ?></td>
                    <td>
                        <button class="btn btn-sm" onclick="editUser(<?= htmlspecialchars(json_encode(array_merge($s, ['user_type' => 'staff', 'user_id' => $s['staff_id'], 'role' => $s['role']]))) ?>)" style="margin-right:5px">✏️ Edit</button>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this staff member?');">
                            <input type="hidden" name="action" value="delete_user">
                            <input type="hidden" name="user_id" value="<?= $s['staff_id'] ?>">
                            <input type="hidden" name="user_type" value="staff">
                            <button class="btn btn-sm btn-red">🗑️ Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </table>
            </div>

        <?php elseif($view === 'agency_pending_requests' && $app->isAgencyAdmin()): 
            $agencyId = $_SESSION['user']['agency_id'];
            $allAgencyRentals = $app->getAgencyRentals($agencyId);
            $pendingRentals = array_filter($allAgencyRentals, function($r) { return $r['status'] === 'pending'; });
        ?>
            <h2>⏳ Pending Rental Requests</h2>

            <div class="card">
                <?php if(empty($pendingRentals)): ?>
                    <p style="color:var(--mute)">No pending rental requests.</p>
                <?php else: ?>
                    <table><tr><th>Car</th><th>Client</th><th>Dates</th><th>Total</th><th>Actions</th></tr>
                    <?php foreach($pendingRentals as $r): ?>
                    <tr>
                        <td><b><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></b></td>
                        <td><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?> <br><small style="color:var(--mute)"><?= $r['phone'] ?? '' ?></small></td>
                        <td><?= $r['start_date'] ?> to <?= $r['end_date'] ?></td>
                        <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                        <td>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="action" value="agent_decision">
                                <input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>">
                                <input type="hidden" name="car_id" value="<?= $r['car_id'] ?>">
                                <button name="decision" value="approve" class="btn btn-sm btn-green" style="margin-right:5px">✓ Approve</button>
                                <button name="decision" value="reject" class="btn btn-sm btn-red">✗ Reject</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </div>

        <?php elseif($view === 'agency_history_rent' && $app->isAgencyAdmin()): 
            $agencyId = $_SESSION['user']['agency_id'];
            $allAgencyRentals = $app->getAgencyRentals($agencyId);
            $historyRentals = array_filter($allAgencyRentals, function($r) { return $r['status'] !== 'pending'; });
        ?>
            <h2>📜 History Rent</h2>
            <div class="card">
                <?php if(empty($historyRentals)): ?>
                    <p style="color:var(--mute)">No rental history yet.</p>
                <?php else: ?>
                    <table><tr><th>Car</th><th>Client</th><th>Dates</th><th>Total</th><th>Status</th></tr>
                    <?php foreach($historyRentals as $r): ?>
                    <tr>
                        <td><b><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></b></td>
                        <td><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?></td>
                        <td><?= $r['start_date'] ?> to <?= $r['end_date'] ?></td>
                        <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                        <td><span class="badge b-<?= $r['status'] ?>"><?= strtoupper($r['status']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </div>

        <?php elseif($view === 'agency_rentals' && $app->isAgencyAdmin()):
            $agencyId = $_SESSION['user']['agency_id'];
            $allRentals = $app->getAgencyRentals($agencyId);
            $pending = [];
            $active = []; // Only ongoing
            foreach($allRentals as $r) {
                if($r['status'] === 'pending') $pending[] = $r;
                elseif($r['status'] === 'ongoing') $active[] = $r;
            }
        ?>
            <div class="content-header">
                <h2>📋 Manage Rentals</h2>
            </div>

            <!-- SECTION 1: PENDING REQUESTS -->
            <div class="card" style="margin-bottom:30px; border-left: 5px solid var(--blue);">
                <h3>⚠️ Pending Requests</h3>
                <?php if(empty($pending)): ?>
                    <p style="color:var(--mute)">No pending requests.</p>
                <?php else: ?>
                    <table>
                        <thead><tr><th>Vehicle</th><th>Client</th><th>Dates</th><th>Total</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach($pending as $r): ?>
                        <tr>
                            <td><b><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></b><br><small><?= $r['license_plate']??'' ?></small></td>
                            <td><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?><br><small><?= $r['phone']??'' ?></small></td>
                            <td><?= $r['start_date'] ?> to <?= $r['end_date'] ?></td>
                            <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                            <td>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="agent_decision">
                                    <input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>">
                                    <input type="hidden" name="car_id" value="<?= $r['car_id'] ?>">
                                    <button name="decision" value="approve" class="btn btn-sm btn-green" style="margin-right:5px">✓ Approve</button>
                                    <button name="decision" value="reject" class="btn btn-sm btn-red">✗ Reject</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- SECTION 2: ACTIVE RENTALS (Ongoing Only) -->
            <div class="card">
                <h3>📋 Active Rentals (Ongoing)</h3>
                <?php if(empty($active)): ?>
                    <p style="color:var(--mute)">No active ongoing rentals.</p>
                <?php else: ?>
                    <table>
                        <thead><tr><th>Vehicle</th><th>Client</th><th>Dates</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach($active as $r): ?>
                        <tr>
                            <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                            <td><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?></td>
                            <td><?= $r['start_date'] ?> to <?= $r['end_date'] ?></td>
                            <td>$<?= number_format($r['total_price'], 2) ?></td>
                            <td><span class="badge b-<?= $r['status'] ?>"><?= strtoupper($r['status']) ?></span></td>
                            <td>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="agent_decision">
                                    <input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>">
                                    <input type="hidden" name="car_id" value="<?= $r['car_id'] ?>">
                                    <input type="hidden" name="decision" value="return">
                                    <button class="btn btn-sm btn-blue">🔄 Return</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

        <?php elseif($view === 'active_rents' && $app->isAgent() && !$app->isAdmin()):
            $agencyId = $_SESSION['user']['agency_id'];
            $activeRentals = $app->getActiveRentals($agencyId);
            $pendingRentals = $app->getPendingRentals($agencyId);
        ?>
            <h2>🏃 Active Rents & Requests</h2>
            
            <div class="card">
                <h3>⏳ Pending Requests</h3>
                <?php if(empty($pendingRentals)): ?>
                    <p style="color:var(--mute)">No pending requests.</p>
                <?php else: ?>
                    <table><tr><th>Client</th><th>Car</th><th>Dates</th><th>Total</th><th>Action</th></tr>
                    <?php foreach($pendingRentals as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['first_name']) ?><br><small><?= $r['phone'] ?></small></td>
                        <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                        <td><?= $r['start_date'] ?> / <?= $r['end_date'] ?></td>
                        <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                        <td>
                            <form method="POST" style="display:inline"><input type="hidden" name="action" value="agent_decision"><input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>"><input type="hidden" name="car_id" value="<?= $r['car_id'] ?>"><button name="decision" value="approve" class="btn btn-green">Accept</button></form>
                            <form method="POST" style="display:inline"><input type="hidden" name="action" value="agent_decision"><input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>"><input type="hidden" name="car_id" value="<?= $r['car_id'] ?>"><button name="decision" value="reject" class="btn btn-red">Reject</button></form>
                        </td>
                    </tr>
                    <?php endforeach; ?></table>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3>🚙 Active Rentals</h3>
                <?php if(empty($activeRentals)): ?>
                    <p style="color:var(--mute)">No active rentals.</p>
                <?php else: ?>
                    <table><tr><th>Client</th><th>Car</th><th>Total Cost</th><th>Action</th></tr>
                    <?php foreach($activeRentals as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['first_name']) ?></td>
                        <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                        <td><strong style="color:var(--green)">$<?= number_format($r['total_price'], 2) ?></strong></td>
                        <td><form method="POST"><input type="hidden" name="action" value="return_car"><input type="hidden" name="rental_id" value="<?= $r['rental_id'] ?>"><input type="hidden" name="car_id" value="<?= $r['car_id'] ?>"><button class="btn btn-blue">Process Return</button></form></td>
                    </tr>
                    <?php endforeach; ?></table>
                <?php endif; ?>
            </div>

        <?php elseif($view === 'rental_history' && $app->isAgent() && !$app->isAdmin()): 
            $agencyId = $_SESSION['user']['agency_id'];
            $history = $app->getAgencyRentals($agencyId);
        ?>
            <h2>📜 Request History</h2>
            <div class="card">
                <table><tr><th>Client</th><th>Car</th><th>Dates</th><th>Total</th><th>Status</th></tr>
                <?php foreach($history as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?></td>
                    <td><?= htmlspecialchars($r['brand'].' '.$r['model']) ?></td>
                    <td><?= $r['start_date'] ?> / <?= $r['end_date'] ?></td>
                    <td>$<?= number_format($r['total_price'], 2) ?></td>
                    <td><span class="badge b-<?= $r['status'] ?>"><?= strtoupper($r['status']) ?></span></td>
                </tr>
                <?php endforeach; ?></table>
            </div>

        <?php elseif($view === 'reviews' && ($app->isAdmin() || $app->isAgencyAdmin())): 
            if ($app->isAdmin()) {
                $reviews = $app->getAllReviews();
            } else {
                $reviews = $app->getAgencyReviews($_SESSION['user']['agency_id']);
            }
        ?>
            <h2>⭐ Client Reviews & Feedback</h2>
            <div class="card">
                <?php if(empty($reviews)): ?>
                    <p style="color:var(--mute)">No reviews found.</p>
                <?php else: ?>
                    <table style="width:100%; border-collapse: collapse;">
                        <tr>
                            <th style="text-align:left; padding:10px; border-bottom:1px solid var(--border);">Rating</th>
                            <th style="text-align:left; padding:10px; border-bottom:1px solid var(--border);">Vehicle</th>
                            <th style="text-align:left; padding:10px; border-bottom:1px solid var(--border);">Client</th>
                            <th style="text-align:left; padding:10px; border-bottom:1px solid var(--border);">Comment</th>
                            <th style="text-align:left; padding:10px; border-bottom:1px solid var(--border);">Date</th>
                        </tr>
                        <?php foreach($reviews as $rv): 
                            $stars = str_repeat('⭐', $rv['rating']);
                            if ($rv['rating'] == 0) $stars = '💩 (0)';
                        ?>
                        <tr>
                            <td style="padding:10px; border-bottom:1px solid var(--border); min-width:100px;"><?= $stars ?></td>
                            <td style="padding:10px; border-bottom:1px solid var(--border);">
                                <b><?= htmlspecialchars($rv['brand'].' '.$rv['model']) ?></b>
                                <?php if($app->isAdmin()): ?><br><small style="color:var(--mute)"><?= htmlspecialchars($rv['agency_name']) ?></small><?php endif; ?>
                            </td>
                            <td style="padding:10px; border-bottom:1px solid var(--border);"><?= htmlspecialchars($rv['first_name'].' '.$rv['last_name']) ?></td>
                            <td style="padding:10px; border-bottom:1px solid var(--border);"><?= nl2br(htmlspecialchars($rv['comment'])) ?></td>
                            <td style="padding:10px; border-bottom:1px solid var(--border);"><?= date('M d, Y', strtotime($rv['created_at'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </div>

        <?php endif; ?>
    </main>

    <div id="modalApproveAgency" class="modal">
        <div class="modal-box">
            <span onclick="closeModals()" class="close">&times;</span>
            <h3>Approve Agency</h3>
            <p>Please set the monthly contract cost for this agency.</p>
            
            <form method="POST" action="">
                <input type="hidden" name="action" value="agency_decision">
                <input type="hidden" name="decision" value="approve">
                <input type="hidden" name="agency_id" id="approve_agency_id">
                
                <div style="margin-bottom: 15px;">
                    <label style="display:block; margin-bottom:5px;">Contract Cost ($)</label>
                    <input type="number" step="0.01" name="contract_cost" required placeholder="0.00" style="width:100%; padding:8px;">
                </div>
                <div style="text-align: right; margin-top: 20px;">
                    <button type="button" class="btn btn-red" onclick="closeModals()">Cancel</button>
                    <button type="submit" class="btn btn-green">✅ Confirm Approval</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Add / Edit Agency (Super Admin) -->
    <div id="modalAddAgency" class="modal">
        <div class="modal-box">
            <span onclick="closeModals()" class="close">&times;</span>
            <h3 id="agency_modal_title">Add Agency</h3>
            <form method="POST" id="agencyForm">
                <input type="hidden" name="action" id="agency_action" value="add_agency">
                <input type="hidden" name="agency_id" id="agency_id">

                <div id="agency_step_1">
                    <div id="agency_step_error" style="display:none; background-color:#f8d7da; color:#721c24; padding:10px; margin-bottom:15px; border-radius:4px;"></div>

                    <div class="form-group">
                        <label>Agency Name</label>
                        <input type="text" id="agency_name" name="name" class="form-control" required placeholder="Agency Name">
                    </div>
                    
                    <div class="form-group">
                        <label>Agency Address</label>
                        <input type="text" id="agency_address" name="address" class="form-control" required placeholder="Oran">
                    </div>

                    <div class="form-group">
                        <label>Phone Number</label>
                        <input type="text" id="agency_phone" name="phone" class="form-control" required placeholder="0555123456">
                    </div>
                    
                    <div class="form-group">
                        <label>Contract Cost ($)</label>
                        <input type="number" step="0.01" id="agency_contract_cost" name="contract_cost" class="form-control" required placeholder="0.00">
                    </div>

                    <div style="text-align: right; margin-top: 15px;">
                        <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                        <button type="button" class="btn btn-blue" onclick="nextAgencyStep()">Next ➡</button>
                    </div>
                </div>

                <div id="agency_step_2" style="display:none;">
                    <h4 style="margin-top:0;">Step 2: Admin Info</h4>
                    <div style="display:flex; gap:10px">
                        <input type="text" name="admin_fname" id="agency_admin_fname" placeholder="Admin First Name" required>
                        <input type="text" name="admin_lname" id="agency_admin_lname" placeholder="Admin Last Name" required>
                    </div>
                    <input type="email" name="admin_email" id="agency_admin_email" placeholder="Admin Email" required>
                    <input type="tel" name="admin_phone" id="agency_admin_phone" placeholder="Admin Phone" required pattern="[0-9]+" title="Phone number must contain only numbers">
                    <input type="password" name="admin_password" id="agency_admin_password" placeholder="Admin Password" required>
                    <div style="display:flex; gap:10px; margin-top:10px;">
                        <button type="button" class="btn" style="flex:1; background:var(--border);" onclick="prevAgencyStep()">Back</button>
                        <button type="submit" class="btn btn-green" style="flex:1" id="agency_submit_btn">Save Agency</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Agency Modal (Super Admin) -->
    <div id="modalEditAgency" class="modal">
        <div class="modal-box">
            <span onclick="closeModals()" class="close">&times;</span>
            <h3>Edit Agency</h3>
            <form method="POST" id="editAgencyForm">
                <input type="hidden" name="action" value="edit_agency">
                <input type="hidden" name="agency_id" id="edit_agency_id">
                
                <div class="form-group">
                    <label>Agency Name</label>
                    <input type="text" name="name" id="edit_agency_name" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label>Agency Address</label>
                    <input type="text" name="address" id="edit_agency_address" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label>Phone Number</label>
                    <input type="tel" name="phone" id="edit_agency_phone" class="form-control" required pattern="[0-9]+" title="Digits only">
                </div>
                
                <div class="form-group">
                    <label>Contract Cost ($)</label>
                    <input type="number" name="contract_cost" id="edit_agency_contract_cost" class="form-control" required step="0.01">
                </div>
                
                <button type="submit" class="btn btn-green" style="width:100%; margin-top:10px">Update Agency</button>
            </form>
        </div>
    </div>

    <div id="modalUser" class="modal"><div class="modal-box"><span onclick="closeModals()" class="close">&times;</span><h3 id="u_title">Add User</h3>
        <form method="POST" id="userForm">
            <input type="hidden" name="action" value="add_user" id="u_action">
            <input type="hidden" name="user_id" id="u_user_id">
            
            <?php if($app->isAgent() && !$app->isAdmin()): ?>
                <input type="hidden" name="role" value="agent" id="u_role"> 
            <?php else: ?>
                <label>Role</label>
                <select name="role" id="u_role" required onchange="toggleAgencyField()">
                    <option value="agent" selected>Agent</option>
                    <option value="mechanic">Mechanic</option>
                    
                    <?php if(!$app->isAgencyAdmin()): ?>
                        <option value="agency_admin">Agency Owner</option>
                    <?php endif; ?>

                    <?php if($app->isAdmin()): ?><option value="admin">Super Admin</option><?php endif; ?>
                </select>
            <?php endif; ?>

            <?php if($app->isAdmin()): ?>
                <div id="u_agency_div">
                    <label id="u_agency_label">Agency</label>
                    <select name="agency_id" id="u_agency_id">
                        <?php foreach($app->getAgencies() as $ag): ?>
                            <option value="<?= $ag['id'] ?>"><?= htmlspecialchars($ag['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php else: ?>
                <input type="hidden" name="agency_id" id="u_agency_id">
                <div id="u_agency_div" style="display:none"></div>
            <?php endif; ?>

            <div style="display:flex; gap:10px">
                <input type="text" name="fname" id="u_fname" placeholder="First Name" required>
                <input type="text" name="lname" id="u_lname" placeholder="Last Name" required>
            </div>
            <input type="email" name="email" id="u_email" placeholder="Email" required>
            <input type="tel" name="phone" id="u_phone" placeholder="Phone" required pattern="[0-9]+" title="Phone number must contain only numbers">
            <input type="text" name="license" id="u_license" placeholder="License (Required for clients)">
            <input type="password" name="password" id="u_password" placeholder="Password">
            <div id="password_note" style="font-size:0.85rem; color:var(--mute); margin-bottom:10px; display:none;">Leave blank to keep current password</div>
            <button class="btn" style="width:100%" id="u_submit_btn">Save User</button>
        </form>
    </div></div>

    <!-- Add / Edit Client (Super Admin) -->
    <div id="modalAddClient" class="modal">
        <div class="modal-box">
            <span onclick="closeModals()" class="close">&times;</span>
            <h3 id="client_modal_title">Add Client</h3>
            <form method="POST" id="clientForm">
                <input type="hidden" name="action" id="client_action" value="add_client">
                <input type="hidden" name="user_id" id="client_user_id">
                <div style="display:flex; gap:10px">
                    <input type="text" name="fname" id="client_fname" placeholder="First Name" required>
                    <input type="text" name="lname" id="client_lname" placeholder="Last Name" required>
                </div>
                <input type="email" name="email" id="client_email" placeholder="Email" required>
                <input type="tel" name="phone" id="client_phone" placeholder="Phone" required pattern="[0-9]+" title="Phone number must contain only numbers">
                <input type="text" name="license" id="client_license" placeholder="Driver License" required>
                <input type="password" name="password" id="client_password" placeholder="Password" required>
                <div id="client_password_note" style="font-size:0.85rem; color:var(--mute); margin-bottom:10px; display:none;">Leave blank to keep current password</div>
                <button class="btn btn-green" style="width:100%" id="client_submit_btn">Save Client</button>
            </form>
        </div>
    </div>

    <?php if($app->isClient()): ?>
    <div id="modalProfile" class="modal"><div class="modal-box"><span onclick="closeModals()" class="close">&times;</span><h3>Update My Profile</h3>
        <form method="POST">
            <input type="hidden" name="action" value="update_profile">
            <div style="display:flex; gap:10px">
                <input type="text" name="fname" value="<?= htmlspecialchars($user['first_name']) ?>" required>
                <input type="text" name="lname" value="<?= htmlspecialchars($user['last_name']) ?>" required>
            </div>
            <label>Email</label><input type="email" name="email" value="<?= htmlspecialchars($user['email']) ?>" required>
            <label>Phone</label><input type="text" name="phone" value="<?= htmlspecialchars($user['phone']) ?>" required>
            <label>License</label><input type="text" name="license" value="<?= htmlspecialchars($user['driver_license']) ?>">
            <label>New Password (Optional)</label><input type="password" name="password" placeholder="Leave blank to keep current">
            <button class="btn btn-green" style="width:100%">Save Changes</button>
        </form>
    </div></div>
    <?php endif; ?>

    <!-- Manual rent UI removed: agents are not allowed to create rentals manually -->

    <div id="modalCar" class="modal"><div class="modal-box"><span onclick="closeModals()" class="close">&times;</span><h3 id="car_modal_title">Add Vehicle</h3>
        <form method="POST" id="carForm">
            <input type="hidden" name="action" value="add_car" id="car_action">
            <input type="hidden" name="car_id" id="car_id">
            <div style="display:flex; gap:10px"><input type="text" name="brand" id="car_brand" placeholder="Brand" required><input type="text" name="model" id="car_model" placeholder="Model" required></div>
            <div style="display:flex; gap:10px"><input type="number" name="year" id="car_year" placeholder="Year" required min="1990"><input type="text" name="plate" id="car_plate" placeholder="Plate" required></div>
            <div style="display:flex; gap:10px"><input type="number" name="price" id="car_price" placeholder="Daily Price" required step="0.01" min="0"><input type="text" name="color" id="car_color" placeholder="Color" required></div>
            <label>Mileage (km)</label><input type="number" name="mileage" id="car_mileage" placeholder="Mileage" required min="0" value="0">
            <button class="btn" style="width:100%" id="car_submit_btn">Add Car</button>
        </form></div></div>

    <script>
        // Car prices data (loaded from PHP)
        <?php 
        $carsData = [];
        foreach($app->getAllCars() as $c) {
            $carsData[$c['car_id']] = $c['daily_price'];
        }
        ?>
        const carPrices = <?= json_encode($carsData) ?>;
        
        function toggleTheme() {
            document.body.classList.toggle('light-mode');
            document.cookie = "theme=" + (document.body.classList.contains('light-mode') ? 'light-mode' : '') + ";path=/;max-age=31536000";
        }

        function toggleMobileMenu() {
            const sidebar = document.querySelector('.sidebar');
            sidebar.classList.toggle('active');
        }

        function closeModals() { 
            document.querySelectorAll('.modal').forEach(m => m.classList.remove('active'));
            // Reset queue form
            if(document.getElementById('queue_notes')) document.getElementById('queue_notes').value = '';
            // Reset total display
            const totalDisplay = document.getElementById('total_price_display');
            if (totalDisplay) totalDisplay.style.display = 'none';
            // Reset manual rent total display
            const manualTotalDisplay = document.getElementById('manual_total_price_display');
            if (manualTotalDisplay) manualTotalDisplay.style.display = 'none';
            // Reset car form
            resetCarForm();
        }
        
        function resetCarForm() {
            document.getElementById('car_modal_title').innerText = 'Add Vehicle';
            document.getElementById('car_action').value = 'add_car';
            document.getElementById('car_id').value = '';
            document.getElementById('car_brand').value = '';
            document.getElementById('car_model').value = '';
            document.getElementById('car_year').value = '';
            document.getElementById('car_plate').value = '';
            document.getElementById('car_price').value = '';
            document.getElementById('car_color').value = '';
            document.getElementById('car_mileage').value = '0';
            document.getElementById('car_submit_btn').innerText = 'Add Car';
            if (document.getElementById('carForm')) document.getElementById('carForm').reset();
        }
        
        function editCar(car) {
            document.getElementById('car_modal_title').innerText = 'Edit Vehicle';
            document.getElementById('car_action').value = 'edit_car';
            document.getElementById('car_id').value = car.car_id;
            document.getElementById('car_brand').value = car.brand || '';
            document.getElementById('car_model').value = car.model || '';
            document.getElementById('car_year').value = car.year || '';
            document.getElementById('car_plate').value = car.license_plate || '';
            document.getElementById('car_price').value = car.daily_price || '';
            document.getElementById('car_color').value = car.color || '';
            document.getElementById('car_mileage').value = car.mileage || '0';
            document.getElementById('car_submit_btn').innerText = 'Update Car';
            document.getElementById('modalCar').classList.add('active');
        }
        function book(id) { 
            document.getElementById('book_car_id').value=id; 
            // Get daily price from car data
            const dailyPrice = carPrices[id] || 0;
            document.getElementById('book_daily_price').value = dailyPrice;
            document.getElementById('bookModal').classList.add('active'); 
            // Reset dates and total
            document.getElementById('start_date').value = '';
            document.getElementById('end_date').value = '';
            calculateTotal();
        }
        
        function calculateTotal() {
            const startDate = document.getElementById('start_date').value;
            const endDate = document.getElementById('end_date').value;
            const dailyPrice = parseFloat(document.getElementById('book_daily_price').value) || 0;
            const totalDisplay = document.getElementById('total_price_display');
            
            if (startDate && endDate && dailyPrice > 0) {
                const start = new Date(startDate);
                const end = new Date(endDate);
                if (end >= start) {
                    const days = Math.floor((end - start) / (1000 * 60 * 60 * 24)) + 1;
                    const total = days * dailyPrice;
                    document.getElementById('total_amount').textContent = total.toFixed(2);
                    totalDisplay.style.display = 'block';
                } else {
                    totalDisplay.style.display = 'none';
                }
            } else {
                totalDisplay.style.display = 'none';
            }
        }
        
        function openRentModel(brand, model, price) {
             document.getElementById('book_car_id').value = ''; // ID is not used for model based booking
             document.getElementById('book_brand').value = brand;
             document.getElementById('book_model').value = model;
             document.getElementById('book_daily_price').value = price;
             
             document.getElementById('bookModal').classList.add('active'); 
             // Reset dates and total
             document.getElementById('start_date').value = '';
             document.getElementById('end_date').value = '';
             calculateTotal();
        }
        
        function editUser(u) {
            document.getElementById('u_title').innerText = 'Edit ' + (u.role === 'client' ? 'Client' : 'Staff');
            document.getElementById('u_action').value = 'edit_user';
            document.getElementById('u_user_id').value = u.user_id || u.client_id || u.staff_id;
            document.getElementById('u_fname').value = u.first_name || '';
            document.getElementById('u_lname').value = u.last_name || '';
            document.getElementById('u_email').value = u.email || '';
            document.getElementById('u_phone').value = u.phone || '';
            document.getElementById('u_license').value = u.license_number || u.driver_license || '';
            
            // Set role first
            if (document.getElementById('u_role')) {
                document.getElementById('u_role').value = u.role || 'client';
            }
            
            // Handle Agency Field
            const agencySelect = document.getElementById('u_agency_id');
            if (agencySelect) {
                if (agencySelect.tagName === 'SELECT') {
                    if (u.agency_id) {
                        agencySelect.value = u.agency_id;
                    } else {
                        agencySelect.value = '';
                    }
                } else {
                    agencySelect.value = u.agency_id || '';
                }
            }
            
            updateLicenseRequirement();
            toggleAgencyField(); // Ensure correct visibility based on role
            
            document.getElementById('u_password').required = false;
            document.getElementById('u_password').placeholder = 'Leave blank to keep current password';
            document.getElementById('password_note').style.display = 'block';
            document.getElementById('u_submit_btn').innerText = 'Update User';
            document.getElementById('modalUser').classList.add('active');
        }

        function openAddUser() {
            document.getElementById('u_title').innerText = 'Add User';
            document.getElementById('u_action').value = 'add_user';
            document.getElementById('u_user_id').value = '';
            document.getElementById('userForm').reset();
            document.getElementById('u_password').required = true;
            document.getElementById('u_password').placeholder = 'Password';
            document.getElementById('password_note').style.display = 'none';
            document.getElementById('u_submit_btn').innerText = 'Add User';
            if (document.getElementById('u_role')) {
                document.getElementById('u_role').value = 'client';
                updateLicenseRequirement();
                toggleAgencyField();
            }
            document.getElementById('modalUser').classList.add('active');
        }

        function openAddUserModal(agencyId = null) {
            document.getElementById('u_title').innerText = 'Add New User';
            document.getElementById('u_action').value = 'add_user';
            document.getElementById('u_user_id').value = '';
            document.getElementById('userForm').reset();
            
            // If an agencyId is passed (from the Manage Staff view), set it in the dropdown
            if (agencyId) {
                const agencySelect = document.getElementById('u_agency_id');
                const agencyLabel = document.getElementById('u_agency_label');
                if (agencySelect) {
                    if (agencySelect.tagName === 'SELECT') {
                        agencySelect.value = agencyId;
                        // Ensure it's visible
                        if (agencySelect.style.display === 'none') {
                            agencySelect.style.display = 'block';
                        }
                        if (agencyLabel && agencyLabel.style.display === 'none') {
                            agencyLabel.style.display = 'block';
                        }
                    } else {
                        // Hidden input
                        agencySelect.value = agencyId;
                    }
                }
            }
            
            document.getElementById('u_password').required = true;
            document.getElementById('u_password').placeholder = 'Password';
            document.getElementById('password_note').style.display = 'none';
            document.getElementById('u_submit_btn').innerText = 'Add User';
            if (document.getElementById('u_role')) {
                document.getElementById('u_role').value = 'client';
                updateLicenseRequirement();
                toggleAgencyField();
            }
            document.getElementById('modalUser').classList.add('active');
        }

        function openAddStaff() {
            document.getElementById('u_title').innerText = 'Add Staff';
            document.getElementById('u_action').value = 'add_user';
            document.getElementById('u_user_id').value = '';
            document.getElementById('userForm').reset();
            document.getElementById('u_password').required = true;
            document.getElementById('u_password').placeholder = 'Password';
            document.getElementById('password_note').style.display = 'none';
            document.getElementById('u_submit_btn').innerText = 'Add Staff';
            if (document.getElementById('u_role')) {
                document.getElementById('u_role').value = 'agent';
                updateLicenseRequirement();
                toggleAgencyField();
            }
            document.getElementById('modalUser').classList.add('active');
        }

        function updateLicenseRequirement() {
            const roleSelect = document.getElementById('u_role');
            const licenseInput = document.getElementById('u_license');
            const agencySelect = document.getElementById('u_agency_id');
            const agencyLabel = document.getElementById('u_agency_label');
            
            if (roleSelect && licenseInput) {
                if (roleSelect.value === 'client') {
                    licenseInput.required = true;
                    licenseInput.placeholder = 'License (Required for clients)';
                } else {
                    licenseInput.required = false;
                    licenseInput.placeholder = 'License (Not required for staff)';
                }
            }
            
            // Show/hide agency dropdown for Super Admin when adding staff (not clients or admins)
            // This logic is now handled by toggleAgencyField()
        }

        function toggleAgencyField() {
            const roleSelect = document.getElementById('u_role');
            const agencyDiv = document.getElementById('u_agency_div');
            const agencySelect = document.getElementById('u_agency_id');
            
            if (!roleSelect || !agencyDiv) return;

            const role = roleSelect.value;
            
            if (role === 'admin' || role === 'client') {
                // Super Admin or Client doesn't belong to an agency
                agencyDiv.style.display = 'none';
                if(agencySelect) {
                    agencySelect.removeAttribute('required');
                    agencySelect.value = ''; // Clear it
                }
            } else {
                // Everyone else (Agent, Mechanic, Agency Owner) needs an agency
                agencyDiv.style.display = 'block';
                if(agencySelect && agencySelect.tagName === 'SELECT') {
                    agencySelect.setAttribute('required', 'required');
                }
            }
        }

        // Update license requirement when role changes
        document.addEventListener('DOMContentLoaded', function() {
            const roleSelect = document.getElementById('u_role');
            if (roleSelect) {
                roleSelect.addEventListener('change', updateLicenseRequirement);
            }
        });

        function openApproveAgency(id) {
            document.getElementById('approve_agency_id').value = id;
            document.getElementById('modalApproveAgency').classList.add('active');
        }

        function validateApproveForm() {
            const contractCostField = document.getElementById('approve_contract_cost');
            const contractCost = contractCostField ? contractCostField.value : '';
            
            if (!contractCost || contractCost.trim() === '' || isNaN(parseFloat(contractCost)) || parseFloat(contractCost) < 0) {
                alert('Please enter a valid contract cost (must be 0 or greater).');
                if (contractCostField) {
                    contractCostField.focus();
                }
                return false;
            }
            return true;
        }

        function rejectAgency() {
            const agencyId = document.getElementById('approve_agency_id').value;
            if (confirm('Are you sure you want to reject this agency?')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `
                    <input type="hidden" name="action" value="agency_decision">
                    <input type="hidden" name="agency_id" value="${agencyId}">
                    <input type="hidden" name="decision" value="rejected">
                    <input type="hidden" name="contract_cost" value="0">
                `;
                document.body.appendChild(form);
                form.submit();
            }
        }

        function editClient(client) {
            document.getElementById('client_modal_title').innerText = 'Edit Client';
            document.getElementById('client_action').value = 'edit_client'; // FIX: Set action to edit_client
            document.getElementById('client_user_id').value = client.client_id;
            document.getElementById('client_fname').value = client.first_name || '';
            document.getElementById('client_lname').value = client.last_name || '';
            document.getElementById('client_email').value = client.email || '';
            document.getElementById('client_phone').value = client.phone || '';
            document.getElementById('client_license').value = client.driver_license || '';
            document.getElementById('client_password').required = false;
            document.getElementById('client_password').placeholder = 'Leave blank to keep current password';
            document.getElementById('client_password_note').style.display = 'block';
            document.getElementById('client_submit_btn').innerText = 'Update Client';
            document.getElementById('modalAddClient').classList.add('active');
        }

        function openAddClient() {
            document.getElementById('client_modal_title').innerText = 'Add Client';
            document.getElementById('client_action').value = 'add_client'; // FIX: Reset action to add_client
            document.getElementById('client_user_id').value = '';
            document.getElementById('clientForm').reset();
            document.getElementById('client_password').required = true;
            document.getElementById('client_password').placeholder = 'Password';
            document.getElementById('client_password_note').style.display = 'none';
            document.getElementById('client_submit_btn').innerText = 'Add Client';
            document.getElementById('modalAddClient').classList.add('active');
        }

        function manageAgencyStaff(agency) {
            // Navigate to the agency staff management page
            window.location.href = '?view=manage_agencies&agency_staff=' + agency.id;
        }

        function openAddAgencyStaff(agencyId) {
            document.getElementById('u_title').innerText = 'Add Staff Member';
            document.getElementById('u_action').value = 'add_user';
            document.getElementById('u_user_id').value = '';
            
            // Reset form first
            document.getElementById('userForm').reset();
            
            // Set role to agent by default for staff additions
            const roleSelect = document.getElementById('u_role');
            if (roleSelect) {
                roleSelect.value = 'agent';
            }
            
            // Set agency ID - must be done after reset and role is set
            const agencySelect = document.getElementById('u_agency_id');
            const agencyLabel = document.getElementById('u_agency_label');
            if (agencySelect && agencyId) {
                if (agencySelect.tagName === 'SELECT') {
                    agencySelect.value = agencyId;
                    // Show the agency dropdown since we're adding staff
                    if (agencySelect.style.display === 'none') {
                        agencySelect.style.display = 'block';
                    }
                    if (agencyLabel && agencyLabel.style.display === 'none') {
                        agencyLabel.style.display = 'block';
                    }
                } else {
                    agencySelect.value = agencyId;
                }
            }
            
            // Update license requirement (this will also handle showing agency dropdown)
            updateLicenseRequirement();
            
            // Ensure agency is set after updateLicenseRequirement
            if (agencySelect && agencyId && agencySelect.tagName === 'SELECT') {
                agencySelect.value = agencyId;
            }
            
            document.getElementById('u_password').required = true;
            document.getElementById('u_password').placeholder = 'Password';
            document.getElementById('password_note').style.display = 'none';
            document.getElementById('u_submit_btn').innerText = 'Add Staff';
            
            document.getElementById('modalUser').classList.add('active');
        }

        // Fix return date validation and calculate total
        document.addEventListener('DOMContentLoaded', function() {
            const startDate = document.getElementById('start_date');
            const endDate = document.getElementById('end_date');
            const manualStartDate = document.getElementById('manual_start_date');
            const manualEndDate = document.getElementById('manual_end_date');
            
            if (startDate && endDate) {
                startDate.addEventListener('change', function() {
                    endDate.min = this.value;
                    if (endDate.value && endDate.value < this.value) {
                        endDate.value = this.value;
                    }
                    calculateTotal();
                });
                endDate.addEventListener('change', calculateTotal);
            }
            
            if (manualStartDate && manualEndDate) {
                manualStartDate.addEventListener('change', function() {
                    manualEndDate.min = this.value;
                    if (manualEndDate.value && manualEndDate.value < this.value) {
                        manualEndDate.value = this.value;
                    }
                    calculateManualTotal();
                });
                manualEndDate.addEventListener('change', calculateManualTotal);
            }
            
            // Add event listener for car selection change in manual rent
            const manualCarSelect = document.getElementById('manual_car_id');
            if (manualCarSelect) {
                manualCarSelect.addEventListener('change', calculateManualTotal);
            }
        });

        function calculateManualTotal() {
            const startDate = document.getElementById('manual_start_date').value;
            const endDate = document.getElementById('manual_end_date').value;
            const carSelect = document.getElementById('manual_car_id');
            const totalDisplay = document.getElementById('manual_total_price_display');
            
            if (!carSelect || !carSelect.selectedOptions[0]) {
                totalDisplay.style.display = 'none';
                return;
            }
            
            const dailyPrice = parseFloat(carSelect.selectedOptions[0].getAttribute('data-price')) || 0;
            
            if (startDate && endDate && dailyPrice > 0) {
                const start = new Date(startDate);
                const end = new Date(endDate);
                if (end >= start) {
                    const days = Math.floor((end - start) / (1000 * 60 * 60 * 24)) + 1;
                    const total = days * dailyPrice;
                    document.getElementById('manual_total_amount').textContent = total.toFixed(2);
                    totalDisplay.style.display = 'block';
                } else {
                    totalDisplay.style.display = 'none';
                }
            } else {
                totalDisplay.style.display = 'none';
            }
        }

        function finishRepair(id, maintenanceId) { 
            document.getElementById('rep_car_id').value=id; 
            document.getElementById('modalRepair').classList.add('active'); 
        }

        function addToQueue(carId) {
            document.getElementById('queue_car_id').value = carId;
            document.getElementById('queue_notes').value = '';
            document.getElementById('modalAddQueue').classList.add('active');
        }

        function openProfile() { document.getElementById('modalProfile').classList.add('active'); }

        function nextAgencyStep() {
            // 1. Get Values
            const name = document.getElementById('agency_name').value.trim();
            const address = document.getElementById('agency_address').value.trim(); // Changed from email
            const phone = document.getElementById('agency_phone').value.trim();
            const cost = document.getElementById('agency_contract_cost').value.trim();
            const errorBox = document.getElementById('agency_step_error');

            // 2. Reset Error
            errorBox.style.display = 'none';
            errorBox.innerText = '';
            let errorMsg = '';

            // 3. Validate
            if (!name || !address || !phone || !cost) {
                errorMsg = '⚠️ Please fill in all fields (Name, Address, Phone, Cost).';
            } 
            else if (!/^\d+$/.test(phone)) {
                errorMsg = '⚠️ Invalid Phone: Digits only (0-9).';
            }

            // 4. Show Error or Proceed
            if (errorMsg) {
                errorBox.innerText = errorMsg;
                errorBox.style.display = 'block';
                return;
            }

            // Success: Move to Step 2
            document.getElementById('agency_step_1').style.display = 'none';
            document.getElementById('agency_step_2').style.display = 'block';
        }

        function prevAgencyStep() {
            document.getElementById('agency_step_2').style.display = 'none';
            document.getElementById('agency_step_1').style.display = 'block';
        }

        function editAgency(agency) {
            document.getElementById('edit_agency_id').value = agency.id;
            document.getElementById('edit_agency_name').value = agency.name;
            document.getElementById('edit_agency_address').value = agency.address; // Map address
            document.getElementById('edit_agency_phone').value = agency.phone;
            document.getElementById('edit_agency_contract_cost').value = agency.contract_cost;
            document.getElementById('modalEditAgency').classList.add('active');
        }

        function openAddAgency() {
            document.getElementById('agency_modal_title').innerText = 'Add Agency';
            document.getElementById('agency_action').value = 'add_agency';
            document.getElementById('agency_id').value = '';
            document.getElementById('agencyForm').reset();
            document.getElementById('agency_step_1').style.display = 'block';
            document.getElementById('agency_step_2').style.display = 'none';
            document.getElementById('modalAddAgency').classList.add('active');
        }
        function fillLogin(email, password) {
            document.getElementById('login_email').value = email;
            document.getElementById('login_password').value = password;
        }
        function toggleSidebar() {
            document.querySelector('.sidebar').classList.toggle('active');
        }

        // CLOSE MODAL ON OUTSIDE CLICK
        window.onclick = function(event) {
            // Check if the clicked element is the modal overlay itself (has class 'modal')
            if (event.target.classList.contains('modal')) {
                closeModals();
            }
        }
    </script>
</body>
</html>

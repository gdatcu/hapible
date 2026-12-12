<?php
class RegisterController {
    public static function handle() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') Http::error("Only POST is accepted.", 405);
        $in = Http::input();

        $name = trim((string)($in['name'] ?? trim(($in['first_name'] ?? '') . ' ' . ($in['last_name'] ?? ''))));
        $email = trim((string)($in['email'] ?? ''));
        $username = trim((string)($in['username'] ?? $email));
        $password = (string)($in['password'] ?? '');
        $role = (string)($in['role'] ?? 'candidate');
        $company = trim((string)($in['company_name'] ?? ''));

        if ($role === 'jobseeker') $role = 'candidate';
        if (!in_array($role, ['candidate', 'employer'], true)) Http::error("Role must be candidate or employer.");
        if ($name === '' || $username === '' || $email === '' || $password === '') Http::error("All required fields must be provided.");
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) Http::error("Please enter a valid email address.");
        if (strlen($password) < 8) Http::error("Password must be at least 8 characters.");
        if ($role === 'employer' && $company === '') Http::error("Company name is required for employers.");

        if (row("SELECT id FROM users WHERE username = ? OR email = ?", "ss", [$username, $email])) {
            Http::error("An account with that username or email already exists.", 409);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $st = q("INSERT INTO users (name, username, password, email, role, company_name) VALUES (?,?,?,?,?,?)",
                "ssssss", [$name, $username, $hash, $email, $role, $company]);
        Http::json(["success" => "User registered", "id" => $st->insert_id], 201);
    }
}
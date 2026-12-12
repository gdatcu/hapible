<?php
class RegisterController {
    public static function handle() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') Http::error("Only POST is accepted.", 405);
        $in = Http::input();
        if (!isset($in['name'])) {
            // Older clients send first_name + last_name.
            $part = fn($k) => is_scalar($in[$k] ?? null) ? trim((string)$in[$k]) : '';
            $in['name'] = trim($part('first_name') . ' ' . $part('last_name'));
        }
        $name = V::str($in, 'name', 'Name', 100);
        $email = V::str($in, 'email', 'Email', 255);
        if (!isset($in['username']) || $in['username'] === '') $in['username'] = $email;
        $username = V::str($in, 'username', 'Username', 100);
        $password = is_scalar($in['password'] ?? null) ? (string)$in['password'] : '';
        $role = is_scalar($in['role'] ?? null) ? (string)$in['role'] : 'candidate';
        $company = V::str($in, 'company_name', 'Company name', 150);

        if ($role === 'jobseeker') $role = 'candidate';
        if (!in_array($role, ['candidate', 'employer'], true)) Http::error("Role must be candidate or employer.");
        if ($name === '' || $username === '' || $email === '' || $password === '') Http::error("All required fields must be provided.");
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) Http::error("Please enter a valid email address.");
        V::username($username);
        V::password($password);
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

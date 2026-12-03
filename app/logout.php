<?php
require __DIR__ . '/../src/bootstrap.php';
(new \Pharmaco\Auth\AuthService())->logout();
header('Location: Login.php');

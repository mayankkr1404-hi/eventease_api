<?php

require_once __DIR__ . "/utils/cors.php";
require_once __DIR__ . "/utils/response.php";

sendResponse(
    true,
    "Welcome to EventEase API!",
    [
        "project" => "EventEase",
        "version" => "1.0.0",
        "status" => "running"
    ]
);
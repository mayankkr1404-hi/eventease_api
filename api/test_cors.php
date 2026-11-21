<?php

require_once __DIR__ . "/../utils/cors.php";

require_once __DIR__ . "/../utils/response.php";

sendResponse(
    true,
    "EventEase CORS configuration is working!",
    ["cors" => "enabled"]
);
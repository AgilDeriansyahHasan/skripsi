<?php

$conn = mysqli_connect(
    "localhost",
    "root",
    "",
    "pureair_aqi"
);

if (!$conn) {
    die("Connection failed");
}

?>
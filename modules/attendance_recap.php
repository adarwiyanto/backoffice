<?php
// Compatibility route for old bookmarks; retain query parameters.
$q=$_GET;$q['p']='attendance';$q['tab']='recap';header('Location: ?'.http_build_query($q));exit;

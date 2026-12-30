<?php
$meta['aws_region'] = array('string');
$meta['aws_access_key'] = array('string');
$meta['aws_secret_key'] = array('password');
$meta['url_expiration'] = array('numeric', '_min' => 1, '_max' => 604800);
$meta['allowed_s3_buckets'] = array('string');

// CloudFront settings
$meta['cf_key_pair_id']      = array('string');
$meta['cf_private_key_file'] = array('string');
$meta['cf_private_key_pem']  = array('password');
$meta['cf_url_expiration']   = array('numeric', '_min' => 1, '_max' => 31536000);
$meta['cf_cookie_domain']    = array('string');
$meta['cf_cookie_path']      = array('string');
$meta['cf_cookie_samesite']  = array('multichoice', '_choices' => array('Lax', 'Strict', 'None'));
$meta['allowed_cf_domains']  = array('string');

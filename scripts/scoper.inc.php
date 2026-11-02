<?php
return array(
    'prefix' => 'MoeVibeVendor',
    'expose-global-classes' => false,
    'expose-global-functions' => false,
    'expose-global-constants' => false,
    'finders' => array(Symfony\Component\Finder\Finder::create()->files()->in(__DIR__.'/../wordpress/vendor')->exclude(array('composer','bin'))->notName('autoload.php')),
);

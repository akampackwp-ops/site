<?php
declare(strict_types=1);

/**
 * Built-in fallback release identity.
 * Each installed site may override the displayed version through private
 * updater state; this constant remains the fallback for installations that
 * have not created or imported a Kaveh release package.
 */
const CMS_VERSION = '1.0.0';
const CMS_UPDATE_CHANNEL = 'stable';

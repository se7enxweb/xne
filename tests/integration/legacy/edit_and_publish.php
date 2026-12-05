<?php
// Run by bin/php/ezexec.php in a migrated install: the administrator edits the root folder (node 2) and publishes a
// new version through the kernel's own publish operation; prints PUBLISHED <version> when the new version is live.
// ezexec.php exits 0 only when the script returns 1 (what an include returns without a return statement): 1 is
// success here, 0 a failure.
$admin = eZUser::fetchByName( 'admin' );
if ( !$admin instanceof eZUser )
{
    echo "FAIL: no admin user\n";
    return 0;
}
eZUser::setCurrentlyLoggedInUser( $admin, $admin->attribute( 'contentobject_id' ) );
$node = eZContentObjectTreeNode::fetch( 2 );
$object = $node instanceof eZContentObjectTreeNode ? $node->object() : null;
if ( !$object instanceof eZContentObject )
{
    echo "FAIL: no object at node 2\n";
    return 0;
}
$before = (int) $object->attribute( 'current_version' );
$dm = $object->dataMap();
$key = isset( $dm['name'] ) ? 'name' : ( isset( $dm['title'] ) ? 'title' : key( $dm ) );
$ok = eZContentFunctions::updateAndPublishObject( $object, array( 'attributes' => array( $key => 'xne migrated ' . date( 'c' ) ) ) );
eZContentObject::clearCache();
$object = eZContentObject::fetch( $object->attribute( 'id' ) );
$after = (int) $object->attribute( 'current_version' );
if ( !$ok || $after <= $before )
{
    echo "FAIL: version $before -> $after\n";
    return 0;
}
echo "PUBLISHED $after (was $before)\n";
return 1;

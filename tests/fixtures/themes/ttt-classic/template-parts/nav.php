<nav>
<?php
foreach ( array( 'a', 'b', 'c' ) as $ttt_item ) {
	get_template_part( 'template-parts/nav', 'item', array( 'item' => $ttt_item ) );
}
?>
</nav>

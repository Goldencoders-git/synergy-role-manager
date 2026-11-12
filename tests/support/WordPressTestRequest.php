<?php
if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request {
        private $params;

        public function __construct( array $params = array() ) {
            $this->params = $params;
        }

        public function get_param( $key ) {
            return $this->params[ $key ] ?? null;
        }
    }
}
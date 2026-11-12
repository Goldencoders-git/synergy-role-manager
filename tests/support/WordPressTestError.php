<?php
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        protected $code;
        protected $message;
        protected $data;

        public function __construct( $code = '', $message = '', $data = array() ) {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        public function get_error_code() {
            return $this->code;
        }

        public function get_error_message() {
            return $this->message;
        }

        public function get_data() {
            return $this->data;
        }

        public function get_error_status() {
            return is_array( $this->data ) && isset( $this->data['status'] ) ? (int) $this->data['status'] : 0;
        }

        public function get_status() {
            return $this->get_error_status();
        }
    }
}
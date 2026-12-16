# Varnish configuration for MONEI Payment Module
# This file needs to be included in your main VCL file, before Magento's subroutines: a return ends a subroutine

# Ensure payment processing endpoints are never cached
sub vcl_recv {
    # Skip caching for all MONEI payment processing URLs
    if (req.url ~ "^/monei/payment/") {
        return (pass);
    }

    # Skip caching for callback URLs (which are POST requests)
    if (req.url ~ "^/monei/payment/callback") {
        return (pass);
    }
    
    # Handle MONEI-specific headers
    if (req.http.MONEI-Signature) {
        return (pass);
    }

    # The agent feed: the module caches it, and Varnish grace would keep it public after agent sales are off
    if (req.url ~ "/monei-agent-feed\.jsonl\.gz(\?.*)?$") {
        return (pass);
    }
}

# Keep the agent feed's own Cache-Control: Magento's vcl_deliver sets no-store on every URL outside media and static
sub vcl_deliver {
    if (req.url ~ "/monei-agent-feed\.jsonl\.gz(\?.*)?$") {
        return (deliver);
    }
}

# Ensure payment-related cookies are properly handled
sub vcl_hash {
    # Include cookies for payment pages in cache key
    if (req.url ~ "^/checkout/") {
        hash_data(req.http.cookie);
    }
} 
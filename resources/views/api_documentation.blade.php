<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MamboPay API Documentation</title>
    <!-- Include Prism CSS -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/prism/1.23.0/themes/prism.min.css" rel="stylesheet">
    <style>
        .container {
            padding: 20px;
            max-width: 800px;
            margin: auto;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>MamboPay API Documentation</h1>

        <h2>General Information</h2>
        <p><strong>Base URL:</strong> https://api.mambopay.net/api/v1/</p>
        <h3>Headers:</h3>
        <pre><code class="language-http">
Authorization: Bearer &lt;your_token&gt;
Accept: application/json
Content-Type: application/json
</code></pre>

        <h2>Agent Endpoints</h2>
        <h3>Get All Agents</h3>
        <pre><code class="language-http">GET /agent</code></pre>
        <p>Retrieves a list of all agents.</p>
        <pre><code class="language-json">[
    {
        "id": 1,
        "agent_name": "John Doe",
        "merchant_id": 1,
        "merchant_name": "Merchant One",
        "msisdn": "1234567890",
        "status": "active",
        "created_at": "2024-07-19T00:00:00.000000Z",
        "updated_at": "2024-07-19T00:00:00.000000Z"
    }
]</code></pre>

        <h3>Get Agent by ID</h3>
        <pre><code class="language-http">GET /agent/{id}</code></pre>
        <p>Retrieves details of a specific agent by ID.</p>
        <pre><code class="language-json">{
    "id": 1,
    "agent_name": "John Doe",
    "merchant_id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Create a New Agent</h3>        
        <pre><code class="language-http">POST /agent</code></pre>
        <p>Creates a new agent.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "agent_name": "John Doe",
    "merchant_id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "status": "active"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "agent_name": "John Doe",
    "merchant_id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Update Agent</h3>
        <pre><code class="language-http">PUT /agent/{id}</code></pre>
        <p>Updates an existing agent.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "status": "inactive"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "agent_name": "John Doe",
    "merchant_id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "status": "inactive",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Delete Agent</h3>
        <pre><code class="language-http">DELETE /agent/{id}</code></pre>
        <p>Deletes an agent by ID.</p>
        <pre><code class="language-json">{
    "message": "Agent deleted"
}</code></pre>

        <h2>Merchant Endpoints</h2>
        <h3>Get All Merchants</h3>
        <pre><code class="language-http">GET /merchant</code></pre>
        <p>Retrieves a list of all merchants.</p>
        <pre><code class="language-json">[
    {
        "id": 1,
        "merchant_name": "Merchant One",
        "msisdn": "1234567890",
        "email": "merchant@example.com",
        "address": "123 Main St",
        "category_id": 1,
        "category_name": "Shopping",
        "account_number": "123456789",
        "status": "active",
        "created_at": "2024-07-19T00:00:00.000000Z",
        "updated_at": "2024-07-19T00:00:00.000000Z"
    }
]</code></pre>

        <h3>Get Merchant by ID</h3>
        <pre><code class="language-http">GET /merchant/{id}</code></pre>
        <p>Retrieves details of a specific merchant by ID.</p>
        <pre><code class="language-json">{
    "id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "email": "merchant@example.com",
    "address": "123 Main St",
    "category_id": 1,
    "category_name": "Shopping",
    "account_number": "123456789",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Create a New Merchant</h3>
        <pre><code class="language-http">POST /merchant</code></pre>
        <p>Creates a new merchant.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "email": "merchant@example.com",
    "address": "123 Main St",
    "category_id": 1,
    "category_name": "Shopping",
    "account_number": "123456789",
    "status": "active"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "email": "merchant@example.com",
    "address": "123 Main St",
    "category_id": 1,
    "category_name": "Shopping",
    "account_number": "123456789",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Update Merchant</h3>
        <pre><code class="language-http">PUT /merchant/{id}</code></pre>
        <p>Updates an existing merchant.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "status": "inactive"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "merchant_name": "Merchant One",
    "msisdn": "1234567890",
    "email": "merchant@example.com",
    "address": "123 Main St",
    "category_id": 1,
    "category_name": "Shopping",
    "account_number": "123456789",
    "status": "inactive",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Delete Merchant</h3>
        <pre><code class="language-http">DELETE /merchant/{id}</code></pre>
        <p>Deletes a merchant by ID.</p>
        <pre><code class="language-json">{
    "message": "Merchant deleted"
}</code></pre>

        <!-- Add other endpoints similarly -->

                <h2>Voucher Endpoints</h2>
        
        <h3>Get All Vouchers</h3>
        <pre><code class="language-http">GET /voucher</code></pre>
        <p>Retrieves a list of all vouchers.</p>
        <pre><code class="language-json">[
    {
        "id": 1,
        "voucher_name": "Shopping Voucher",
        "category_id": 1,
        "status": "active",
        "created_at": "2024-07-19T00:00:00.000000Z",
        "updated_at": "2024-07-19T00:00:00.000000Z"
    }
]</code></pre>

        <h3>Get Voucher by ID</h3>
        <pre><code class="language-http">GET /voucher/{id}</code></pre>
        <p>Retrieves details of a specific voucher by ID.</p>
        <pre><code class="language-json">{
    "id": 1,
    "voucher_name": "Shopping Voucher",
    "category_id": 1,
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Create a New Voucher</h3>
        <pre><code class="language-http">POST /voucher</code></pre>
        <p>Creates a new voucher.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "voucher_name": "Shopping Voucher",
    "category_id": 1,
    "status": "active"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "voucher_name": "Shopping Voucher",
    "category_id": 1,
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Update Voucher</h3>
        <pre><code class="language-http">PUT /voucher/{id}</code></pre>
        <p>Updates an existing voucher.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "status": "inactive"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "voucher_name": "Shopping Voucher",
    "category_id": 1,
    "status": "inactive",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Delete Voucher</h3>
        <pre><code class="language-http">DELETE /voucher/{id}</code></pre>
        <p>Deletes a voucher by ID.</p>
        <pre><code class="language-json">{
    "message": "Voucher deleted"
}</code></pre>

        <h3>Get Customer Voucher by ID</h3>
        <pre><code class="language-http">GET /customer-voucher/{id}</code></pre>
        <p>Retrieves details of a specific customer voucher by ID.</p>
        <pre><code class="language-json">{
    "id": 1,
    "customer_name": "Jane Doe",
    "msisdn": "1234567890",
    "voucher_name": "Shopping Voucher",
    "voucher_id": 1,
    "voucher_code": "UNIQUECODE123",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Get Customer Voucher by Code</h3>
        <pre><code class="language-http">GET /customer-voucher/code/{code}</code></pre>
        <p>Retrieves details of a specific customer voucher by voucher code.</p>
        <pre><code class="language-json">{
    "id": 1,
    "customer_name": "Jane Doe",
    "msisdn": "1234567890",
    "voucher_name": "Shopping Voucher",
    "voucher_id": 1,
    "voucher_code": "UNIQUECODE123",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Search Vouchers by MSISDN</h3>
        <pre><code class="language-http">GET /vouchers/search/{msisdn}</code></pre>
        <p>Searches for vouchers associated with a specific MSISDN and aggregates them by voucher category, showing the total amount per category.</p>
        <pre><code class="language-json">[
    {
        "voucher_name": "Shopping Voucher",
        "total_amount": 50000
    }
]</code></pre>

        <h3>Get Aggregated Voucher by MSISDN</h3>
        <pre><code class="language-http">GET /aggregated-voucher/{msisdn}</code></pre>
        <p>Retrieves the aggregated voucher for a specific customer by MSISDN.</p>
        <pre><code class="language-json">{
    "id": 1,
    "voucher_name": "Shopping Voucher",
    "msisdn": "1234567890",
    "total_amount": 50000,
    "unique_code": "DYNAMICCODE123",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>




        <h2>Customer Endpoints</h2>

        <h3>Get All Customers</h3>
        <pre><code class="language-http">GET /api/v1/customer</code></pre>
        <p>Retrieves a list of all customers.</p>
        <pre><code class="language-json">[
    {
        "id": 1,
        "msisdn": "1234567890",
        "customer_name": "John Doe",
        "registration_date": "2024-07-19",
        "status": "active",
        "created_at": "2024-07-19T00:00:00.000000Z",
        "updated_at": "2024-07-19T00:00:00.000000Z"
    }
]</code></pre>

        <h3>Get Customer by ID</h3>
        <pre><code class="language-http">GET /api/v1/customer/{id}</code></pre>
        <p>Retrieves details of a specific customer by ID.</p>
        <pre><code class="language-json">{
    "id": 1,
    "msisdn": "1234567890",
    "customer_name": "John Doe",
    "registration_date": "2024-07-19",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Create a New Customer</h3>
        <pre><code class="language-http">POST /api/v1/customer</code></pre>
        <p>Creates a new customer.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "msisdn": "1234567890",
    "customer_name": "John Doe",
    "registration_date": "2024-07-19",
    "status": "active"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "msisdn": "1234567890",
    "customer_name": "John Doe",
    "registration_date": "2024-07-19",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Update Customer</h3>
        <pre><code class="language-http">PUT /api/v1/customer/{id}</code></pre>
        <p>Updates an existing customer.</p>
        <h4>Request</h4>
        <pre><code class="language-json">{
    "customer_name": "Jane Doe"
}</code></pre>
<h4>Response</h4>
        <pre><code class="language-json">{
    "id": 1,
    "msisdn": "1234567890",
    "customer_name": "Jane Doe",
    "registration_date": "2024-07-19",
    "status": "active",
    "created_at": "2024-07-19T00:00:00.000000Z",
    "updated_at": "2024-07-19T00:00:00.000000Z"
}</code></pre>

        <h3>Delete Customer</h3>
        <pre><code class="language-http">DELETE /api/v1/customer/{id}</code></pre>
        <p>Deletes a customer by ID.</p>
        <pre><code class="language-json">{
    "message": "Customer deleted"
}</code></pre>

        <h3>Check Customer by MSISDN</h3>
        <pre><code class="language-http">GET /api/v1/customer/check/{msisdn}</code></pre>
        <p>Checks if a customer with the given MSISDN exists.</p>
        <pre><code class="language-json">{
    "exists": true
}</code></pre>



<!-- Add other endpoints similarly -->






    </div>

    <!-- Include Prism JS -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.23.0/prism.min.js"></script>
    <!-- Include the language files you need -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.23.0/components/prism-json.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.23.0/components/prism-http.min.js"></script>
</body>
</html>

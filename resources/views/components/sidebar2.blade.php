<!-- Sidebar -->
      <div class="sidebar" data-background-color="dark">
        <div class="sidebar-logo">
          <!-- Logo Header -->
          <div class="logo-header" data-background-color="dark">
            <a href="../index.html" class="logo">
              <img
                src="../assets/img/MamboPay_Logo.png"
                alt="navbar brand"
                class="navbar-brand"
                height="50"
              />
            </a>
            <div class="nav-toggle">
              <button class="btn btn-toggle toggle-sidebar">
                <i class="gg-menu-right"></i>
              </button>
              <button class="btn btn-toggle sidenav-toggler">
                <i class="gg-menu-left"></i>
              </button>
            </div>
            <button class="topbar-toggler more">
              <i class="gg-more-vertical-alt"></i>
            </button>
          </div>
          <!-- End Logo Header -->
        </div>
        <div class="sidebar-wrapper scrollbar scrollbar-inner">
          <div class="sidebar-content">
            <ul class="nav nav-secondary">
              <li class="nav-item">
                <a
                  data-bs-toggle="collapse"
                  href="#dashboard"
                  class="collapsed"
                  aria-expanded="false"
                >
                  <i class="fas fa-home"></i>
                  <p>Dashboard</p>
                  <span class="caret"></span>
                </a>
                <div class="collapse" id="dashboard">
                  <ul class="nav nav-collapse">
                    <li>
                      <a href="https://admin.mambopay.net/dashboard">
                        <span class="sub-item">Dashboard</span>
                      </a>
                    </li>
                  </ul>
                </div>
              </li>
              <li class="nav-section">
                <span class="sidebar-mini-icon">
                  <i class="fa fa-ellipsis-h"></i>
                </span>
                <h4 class="text-section">Components</h4>
              </li>
             
              <li class="nav-item active submenu">
                <a data-bs-toggle="collapse" href="#tables">
                  <i class="fas fa-table"></i>
                  <p>Customer KYC</p>
                  <span class="caret"></span>
                </a>
                <div class="collapse show" id="tables">
                  <ul class="nav nav-collapse">
                    <li>
                      <a href="https://admin.mambopay.net/dashboard/merchants">
                        <span class="sub-item">Merchants</span>
                      </a>
                    </li>

                    <li>
                      <a href="https://admin.mambopay.net/dashboard/branches">
                        <span class="sub-item">Branches</span>
                      </a>
                    </li>

                    <li>
                      <a href="https://admin.mambopay.net/dashboard/agents">
                        <span class="sub-item">Agents</span>
                      </a>
                    </li>
                    
                  </ul>
                </div>
              </li>     
              <li class="nav-item" class="active">
                <a href="https://admin.mambopay.net/dashboard/customers">
                  <i class="fas fa-file"></i>
                  <p>Customers</p>
                  <span class="badge badge-secondary">1</span>
                </a>
              </li>         
              <li class="nav-item">
                <a href="https://admin.mambopay.net/dashboard/reports">
                  <i class="fas fa-file"></i>
                  <p>Reports</p>
                  <span class="badge badge-secondary">1</span>
                </a>
              </li>              
            </ul>
          </div>
        </div>
      </div>
      <!-- End Sidebar -->
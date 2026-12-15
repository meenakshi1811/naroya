<aside class="app-sidebar bg-body-secondary shadow" data-bs-theme="dark"> <!--begin::Sidebar Brand-->
            <div class="sidebar-brand"> <!--begin::Brand Link--> <a href="{{ url('/admin') }}" class="brand-link">  <img src="{{ url('assets/img/fav.png') }}" alt="Noraya" class="brand-image opacity-75 shadow"> <!--end::Brand Image--> <!--begin::Brand Text--> <span class="brand-text fw-light">Noraya</span> <!--end::Brand Text--> </a> <!--end::Brand Link--> </div> <!--end::Sidebar Brand--> <!--begin::Sidebar Wrapper-->
            <div class="sidebar-wrapper">
                <nav class="mt-2"> <!--begin::Sidebar Menu-->
                    <ul class="nav sidebar-menu flex-column" data-lte-toggle="treeview" role="menu" data-accordion="false">
                        <!-- <li class="nav-item"> <a href="{{ url('/admin') }}" class="nav-link active"> <i class="nav-icon bi bi-speedometer"></i>
                                <p>
                                    Dashboard                                   
                                </p>
                            </a>
                           
                        </li>  -->
                      
                        <li class="nav-item"> <a href="{{ url('/admin/doctor') }}" class="nav-link {{  (Request::segment('2') == 'doctor') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                                <p>Doctor</p>
                            </a> </li>
                         <li class="nav-item"> <a href="{{ url('/admin/pending-doctor') }}" class="nav-link {{  (Request::segment('2') == 'pending-doctor') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                            <p>Pending Approval Doctor</p>
                        </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/clinic') }}" class="nav-link {{ (Request::segment('2') == 'clinic') ? 'active': ''}}"> <i class="nav-icon bi bi-hospital"></i>
                            <p>Clinics</p>
                        </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/patient') }}" class="nav-link {{ (Request::segment('2') == 'patient') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                                <p>Patient</p>
                            </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/country') }}" class="nav-link {{ (Request::segment('2') == 'country') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                                <p>Country</p>
                            </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/language') }}" class="nav-link {{ (Request::segment('2') == 'language') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                                <p>Language</p>
                            </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/speciality') }}" class="nav-link {{ (Request::segment('2') == 'speciality') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                            <p>Speciality</p>
                        </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/appointment') }}" class="nav-link {{ (Request::segment('2') == 'appointment') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                            <p>Confirm Appointment</p>
                        </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/request-appointment') }}" class="nav-link {{ (Request::segment('2') == 'request-appointment') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                            <p>Request Appointments</p>
                        </a> </li>
                         <li class="nav-item"> <a href="{{ url('/admin/payment-log') }}" class="nav-link {{ (Request::segment('2') == 'payment-log') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                            <p>Payment-Logs</p>
                        </a> </li> 
                        <li class="nav-item"> <a href="{{ url('/admin/payment-ledger') }}" class="nav-link {{ (Request::segment('2') == 'payment-ledger') ? 'active': ''}}"> <i class="nav-icon bi bi-circle"></i>
                            <p>Payment Ledger</p>
                        </a> </li>
                        <li class="nav-item"> <a href="{{ route('admin.subscription-plans') }}" class="nav-link {{ (Request::segment('2') == 'subscription-plans') ? 'active': ''}}"> <i class="nav-icon bi bi-tags"></i>
                            <p>Subscription Plans</p>
                        </a> </li>
                        <li class="nav-item"> <a href="{{ url('/admin/affiliate') }}" class="nav-link {{ (Request::segment('2') == 'affiliate') ? 'active': ''}}"> <i class="nav-icon bi bi-share"></i>
                            <p>Affiliate</p>
                        </a> </li>
                                                                        
                        <li class="nav-item">
                            <a href="{{ url('/admin/settings') }}" class="nav-link {{ (Request::segment('2') == 'settings') ? 'active' : '' }}">
                                <i class="nav-icon bi bi-gear"></i>
                                <p>Settings</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('admin.profile') }}" class="nav-link {{ (Request::segment('2') == 'profile') ? 'active' : '' }}">
                                <i class="nav-icon bi bi-person"></i>
                                <p>Profile</p>
                            </a>
                        </li>
                    </ul> <!--end::Sidebar Menu-->
                </nav>
            </div> <!--end::Sidebar Wrapper-->
        </aside>